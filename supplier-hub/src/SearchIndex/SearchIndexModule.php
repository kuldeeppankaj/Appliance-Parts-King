<?php

declare( strict_types=1 );

namespace SupplierHub\SearchIndex;

/**
 * Wires the mSupply search index: product save / trash / restore hooks, the
 * "import finished" hooks that already exist in the mSupply plugin, the scheduled
 * tick, and the WP-CLI commands.
 *
 * Inert by default: with APK_PERF_MSUPPLY_INDEX unset (off) and no index ever
 * built, this registers only the WP-CLI command (so the index can be built and
 * compared BEFORE anything is switched on) and adds no hooks to web requests.
 */
final class SearchIndexModule {

	public function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'shub search-index', Cli::class );
		}

		// Hooks only when the feature is asked for, or an index already exists.
		$active = IndexMode::OFF !== IndexMode::configured() || array() !== IndexMode::state();
		if ( ! $active ) {
			return;
		}

		add_action( 'save_post_product', array( $this, 'onSave' ), 20, 1 );
		// Trashed / restored products stay in the index (status is filtered at query time);
		// only a permanent delete removes the row.
		add_action( 'trashed_post', array( $this, 'onRestore' ), 20, 1 );
		add_action( 'untrashed_post', array( $this, 'onRestore' ), 20, 1 );
		add_action( 'before_delete_post', array( $this, 'onRemove' ), 20, 1 );

		// Existing actions fired by the mSupply plugin when an import / sync ends:
		// pick up new products straight away (the import code itself is untouched).
		add_action( 'msce_import_completed', array( $this, 'kick' ) );
		add_action( 'msce_fast_sync_completed', array( $this, 'kick' ) );

		add_action( IndexBuilder::TICK_HOOK, array( $this, 'tick' ) );

		if ( is_admin() ) {
			add_action( 'admin_init', array( $this, 'ensureReady' ) );
		}
	}

	/** @param int $postId */
	public function onSave( $postId ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( (int) $postId ) ) {
			return;
		}
		$this->safely( static fn () => IndexBuilder::upsertOne( (int) $postId ) );
	}

	/** A product was trashed or restored: re-read it (its status changed, it stays indexed). @param int $postId */
	public function onRestore( $postId ): void {
		if ( 'product' === get_post_type( (int) $postId ) ) {
			$this->safely( static fn () => IndexBuilder::upsertOne( (int) $postId ) );
		}
	}

	/** A product was permanently deleted. @param int $postId */
	public function onRemove( $postId ): void {
		if ( 'product' === get_post_type( (int) $postId ) ) {
			$this->safely( static fn () => IndexBuilder::deleteOne( (int) $postId ) );
		}
	}

	/** An import finished: run a tick soon (new products appear in the index). */
	public function kick(): void {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 30, IndexBuilder::TICK_HOOK, array(), IndexBuilder::GROUP );
		}
	}

	public function tick(): void {
		$this->safely( static fn () => IndexBuilder::tick( 25 ) );
	}

	/**
	 * Admin-only housekeeping (never on a front-end request): create the table and the
	 * initial state when the feature is first enabled, and keep the recurring tick
	 * scheduled while it is enabled (or remove it when it is switched off).
	 */
	public function ensureReady(): void {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			if ( false !== wp_cache_get( 'ensure_ready', 'shub_msidx' ) ) {
				return; // checked within the last 10 minutes.
			}
			wp_cache_set( 'ensure_ready', 1, 'shub_msidx', 600 );
		}

		$enabled = IndexMode::OFF !== IndexMode::configured();

		if ( $enabled ) {
			if ( IndexSchema::VERSION !== (string) get_option( IndexSchema::OPTION, '' ) ) {
				$this->safely( static fn () => IndexSchema::create() );
			}
			if ( array() === IndexMode::state() ) {
				IndexMode::saveState( array( 'complete' => false, 'cursor' => 0, 'started_at' => time() ) );
			}
		}

		if ( ! function_exists( 'as_next_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}
		$scheduled = as_next_scheduled_action( IndexBuilder::TICK_HOOK, array(), IndexBuilder::GROUP );
		if ( $enabled && ! $scheduled ) {
			as_schedule_recurring_action( time() + 60, 300, IndexBuilder::TICK_HOOK, array(), IndexBuilder::GROUP );
		} elseif ( ! $enabled && $scheduled && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( IndexBuilder::TICK_HOOK, array(), IndexBuilder::GROUP );
		}
	}

	/** Index maintenance must never break a product save or a page. */
	private function safely( callable $fn ): void {
		try {
			$fn();
		} catch ( \Throwable $e ) {
			if ( function_exists( 'error_log' ) ) {
				error_log( '[supplier-hub] search index: ' . $e->getMessage() );
			}
		}
	}
}
