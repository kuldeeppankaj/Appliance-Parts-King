<?php
/**
 * Plugin orchestrator.
 *
 * Owns the single DI container, wires core services, and boots the plugin once
 * on `plugins_loaded`. Feature layers (Config, Api, Cache, Repository, Routing,
 * Cart, Order, Admin, Rest) register themselves here as they are added in later
 * phases — this class is the composition root.
 *
 * @package EncompassEngine
 */

namespace EncompassEngine;

use EncompassEngine\Admin\CacheToolsPage;
use EncompassEngine\Admin\Menu;
use EncompassEngine\Admin\SettingsPage;
use EncompassEngine\Api\Client;
use EncompassEngine\Cache\Cache;
use EncompassEngine\Cache\ObjectCacheStore;
use EncompassEngine\Cache\TableStore;
use EncompassEngine\Cart\CartEndpoint;
use EncompassEngine\Cart\WooBridge;
use EncompassEngine\Config\Settings;
use EncompassEngine\Frontend\Assets;
use EncompassEngine\Frontend\TemplateLoader;
use EncompassEngine\Order\Canceller;
use EncompassEngine\Order\OrderCreator;
use EncompassEngine\Order\ReferenceNumber;
use EncompassEngine\Order\Returner;
use EncompassEngine\Order\StatusMapper;
use EncompassEngine\Order\StatusSync;
use EncompassEngine\WooCommerce\CustomStatuses;
use EncompassEngine\Repository\AssemblyRepository;
use EncompassEngine\Repository\BrandRepository;
use EncompassEngine\Repository\ModelRepository;
use EncompassEngine\Repository\PartRepository;
use EncompassEngine\Repository\SearchRepository;
use EncompassEngine\Rest\RestController;
use EncompassEngine\Routing\Rewrites;
use EncompassEngine\Routing\TemplateRouter;
use EncompassEngine\Support\Encryptor;
use EncompassEngine\Support\Logger;
use EncompassEngine\Support\Schema;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** Cron hook that reaps expired cache rows. */
	const CACHE_GC_HOOK = 'encompass_engine_cache_gc';

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Guards against double boot.
	 *
	 * @var bool
	 */
	private $booted = false;

	private function __construct() {
		$this->container = new Container();
	}

	/**
	 * Get the shared plugin instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Access the container (used by tests and later feature layers).
	 *
	 * @return Container
	 */
	public function container() {
		return $this->container;
	}

	/**
	 * Resolve a service from the container. Shortcut for ergonomics, e.g.
	 * encompass_engine()->service( PartRepository::class ).
	 *
	 * @param string $id Service id (usually a class name).
	 * @return mixed
	 */
	public function service( $id ) {
		return $this->container->get( $id );
	}

	/**
	 * Boot the plugin. Idempotent.
	 *
	 * @return void
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		$this->register_core_services();
		$this->register_hooks();

		/**
		 * Fires once the engine's core services are registered. Feature
		 * modules and third-party extensions can hook here to register their
		 * own services against the container.
		 *
		 * @param Container $container The shared service container.
		 */
		do_action( 'encompass_engine_booted', $this->container );
	}

	/**
	 * Register the always-on core services.
	 *
	 * @return void
	 */
	private function register_core_services() {
		$this->container->set(
			Logger::class,
			static function () {
				return new Logger();
			}
		);

		$this->container->set(
			Encryptor::class,
			static function () {
				return new Encryptor();
			}
		);

		$this->container->set(
			Settings::class,
			static function ( Container $c ) {
				return new Settings( $c->get( Encryptor::class ) );
			}
		);

		$this->container->set(
			Client::class,
			static function ( Container $c ) {
				return new Client( $c->get( Settings::class ), $c->get( Logger::class ) );
			}
		);

		$this->container->set(
			ObjectCacheStore::class,
			static function () {
				return new ObjectCacheStore();
			}
		);

		$this->container->set(
			TableStore::class,
			static function () {
				return new TableStore();
			}
		);

		$this->container->set(
			Cache::class,
			static function ( Container $c ) {
				return new Cache( $c->get( ObjectCacheStore::class ), $c->get( TableStore::class ) );
			}
		);

		$this->container->set(
			SettingsPage::class,
			static function ( Container $c ) {
				return new SettingsPage( $c->get( Settings::class ), $c->get( Client::class ) );
			}
		);

		$this->container->set(
			CacheToolsPage::class,
			static function ( Container $c ) {
				return new CacheToolsPage( $c->get( Cache::class ) );
			}
		);

		$this->container->set(
			Menu::class,
			static function () {
				return new Menu();
			}
		);

		// --- Repositories (data layer) ---
		$this->container->set(
			BrandRepository::class,
			static function ( Container $c ) {
				return new BrandRepository( $c->get( Client::class ), $c->get( Cache::class ) );
			}
		);

		$this->container->set(
			SearchRepository::class,
			static function ( Container $c ) {
				return new SearchRepository( $c->get( Client::class ), $c->get( Cache::class ) );
			}
		);

		$this->container->set(
			ModelRepository::class,
			static function ( Container $c ) {
				return new ModelRepository( $c->get( Client::class ), $c->get( Cache::class ) );
			}
		);

		$this->container->set(
			AssemblyRepository::class,
			static function ( Container $c ) {
				return new AssemblyRepository( $c->get( Client::class ), $c->get( Cache::class ) );
			}
		);

		$this->container->set(
			PartRepository::class,
			static function ( Container $c ) {
				return new PartRepository( $c->get( Client::class ), $c->get( Cache::class ), $c->get( SearchRepository::class ) );
			}
		);

		// --- Front-end (routing, templates, assets, REST) ---
		$this->container->set(
			TemplateLoader::class,
			static function () {
				return new TemplateLoader();
			}
		);

		$this->container->set(
			Rewrites::class,
			static function ( Container $c ) {
				return new Rewrites( $c->get( Settings::class ) );
			}
		);

		$this->container->set(
			TemplateRouter::class,
			static function ( Container $c ) {
				return new TemplateRouter( $c->get( Settings::class ), $c->get( TemplateLoader::class ) );
			}
		);

		$this->container->set(
			Assets::class,
			static function ( Container $c ) {
				return new Assets( $c->get( Settings::class ) );
			}
		);

		$this->container->set(
			RestController::class,
			static function ( Container $c ) {
				return new RestController(
					$c->get( PartRepository::class ),
					$c->get( AssemblyRepository::class ),
					$c->get( TemplateLoader::class )
				);
			}
		);

		// --- Cart (WooCommerce integration) ---
		$this->container->set(
			CartEndpoint::class,
			static function ( Container $c ) {
				return new CartEndpoint( $c->get( Settings::class ) );
			}
		);

		$this->container->set(
			WooBridge::class,
			static function ( Container $c ) {
				return new WooBridge( $c->get( Settings::class ), $c->get( PartRepository::class ) );
			}
		);

		// --- Orders (lifecycle) ---
		$this->container->set(
			ReferenceNumber::class,
			static function ( Container $c ) {
				return new ReferenceNumber( $c->get( Settings::class ) );
			}
		);

		$this->container->set(
			StatusMapper::class,
			static function () {
				return new StatusMapper();
			}
		);

		$this->container->set(
			CustomStatuses::class,
			static function ( Container $c ) {
				return new CustomStatuses( $c->get( Settings::class ) );
			}
		);

		$this->container->set(
			OrderCreator::class,
			static function ( Container $c ) {
				return new OrderCreator( $c->get( Client::class ), $c->get( Settings::class ), $c->get( ReferenceNumber::class ), $c->get( Logger::class ) );
			}
		);

		$this->container->set(
			StatusSync::class,
			static function ( Container $c ) {
				return new StatusSync( $c->get( Client::class ), $c->get( Settings::class ), $c->get( StatusMapper::class ), $c->get( ReferenceNumber::class ), $c->get( Logger::class ) );
			}
		);

		$this->container->set(
			Canceller::class,
			static function ( Container $c ) {
				return new Canceller( $c->get( Client::class ), $c->get( Settings::class ), $c->get( ReferenceNumber::class ), $c->get( Logger::class ) );
			}
		);

		$this->container->set(
			Returner::class,
			static function ( Container $c ) {
				return new Returner( $c->get( Client::class ), $c->get( Settings::class ), $c->get( ReferenceNumber::class ), $c->get( Logger::class ) );
			}
		);

		// Zoho CRM sync is owned entirely by the Supplier Hub plugin now;
		// the Encompass Zoho module has been removed.
	}

	/**
	 * Register WordPress hooks owned by the orchestrator.
	 *
	 * @return void
	 */
	private function register_hooks() {
		// Translations.
		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Keep the schema current even if the plugin was updated via file copy
		// rather than the normal activation flow.
		add_action( 'admin_init', array( Schema::class, 'maybe_upgrade' ) );

		// Scheduled garbage collection for the bounded cache table.
		add_action( self::CACHE_GC_HOOK, array( $this, 'run_cache_gc' ) );

		// Admin screens (register their own admin_menu/admin_post hooks).
		if ( is_admin() ) {
			$this->container->get( Menu::class )->register();
			$this->container->get( SettingsPage::class )->register();
			$this->container->get( CacheToolsPage::class )->register();
		}

		// Front-end routing/templates/assets. The classes self-gate on the
		// frontend_enabled setting; query vars + REST register unconditionally
		// (harmless, and the REST endpoints are useful even pre-cutover).
		$this->container->get( Rewrites::class )->register();
		$this->container->get( TemplateRouter::class )->register();
		$this->container->get( Assets::class )->register();
		$this->container->get( RestController::class )->register();

		// Cart: the endpoint registers always (the ported templates post to it);
		// WooBridge self-gates on the cart_enabled setting.
		$this->container->get( CartEndpoint::class )->register();
		$this->container->get( WooBridge::class )->register();

		// Orders: each class self-gates on the orders_enabled setting.
		$this->container->get( CustomStatuses::class )->register();
		$this->container->get( OrderCreator::class )->register();
		$this->container->get( StatusSync::class )->register();
		$this->container->get( Canceller::class )->register();
		$this->container->get( Returner::class )->register();
	}

	/**
	 * Load the plugin text domain.
	 *
	 * @return void
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'encompass-engine', false, dirname( ENCOMPASS_ENGINE_BASENAME ) . '/languages' );
	}

	/**
	 * Cron callback: reap expired cache rows.
	 *
	 * @return void
	 */
	public function run_cache_gc() {
		$removed = Schema::purge_expired();
		if ( $removed > 0 ) {
			$this->container->get( Logger::class )->info( 'Cache GC removed expired rows.', array( 'rows' => $removed ) );
		}
	}
}
