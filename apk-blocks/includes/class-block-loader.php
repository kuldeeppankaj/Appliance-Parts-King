<?php
/**
 * Auto-discovers and registers blocks from the build directory.
 *
 * @package APK\Blocks
 */

declare( strict_types=1 );

namespace APK;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Block_Loader
 *
 * Scans a directory for compiled `block.json` files and registers each one with
 * WordPress. New blocks are picked up automatically as long as they compile into
 * their own sub-directory — no changes to the plugin bootstrap are required.
 */
class Block_Loader {

	/**
	 * Absolute path to the directory that holds compiled block folders.
	 *
	 * @var string
	 */
	private string $blocks_dir;

	/**
	 * Constructor.
	 *
	 * @param string $blocks_dir Absolute path to the compiled blocks directory.
	 */
	public function __construct( string $blocks_dir ) {
		$this->blocks_dir = untrailingslashit( $blocks_dir );
	}

	/**
	 * Discover and register every block found in the build directory.
	 *
	 * @return void
	 */
	public function register(): void {
		foreach ( $this->discover_block_paths() as $block_path ) {
			$this->register_block( $block_path );
		}
	}

	/**
	 * Return the list of directories that contain a `block.json` file.
	 *
	 * @return string[] Absolute paths to each block directory.
	 */
	public function discover_block_paths(): array {
		if ( ! is_dir( $this->blocks_dir ) ) {
			return array();
		}

		$manifests = glob( $this->blocks_dir . '/*/block.json' );

		if ( false === $manifests || array() === $manifests ) {
			return array();
		}

		return array_map( 'dirname', $manifests );
	}

	/**
	 * Register a single block from its directory.
	 *
	 * @param string $block_path Absolute path to a directory containing block.json.
	 *
	 * @return void
	 */
	private function register_block( string $block_path ): void {
		// Avoid duplicate registration (e.g. when hooks fire more than once).
		$metadata = $this->read_metadata( $block_path );

		if ( null !== $metadata && \WP_Block_Type_Registry::get_instance()->is_registered( $metadata ) ) {
			return;
		}

		register_block_type( $block_path );
	}

	/**
	 * Read the `name` field from a block's metadata file.
	 *
	 * @param string $block_path Absolute path to a block directory.
	 *
	 * @return string|null The registered block name, or null when unavailable.
	 */
	private function read_metadata( string $block_path ): ?string {
		$file = trailingslashit( $block_path ) . 'block.json';

		if ( ! file_exists( $file ) ) {
			return null;
		}

		$contents = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		if ( false === $contents ) {
			return null;
		}

		$data = json_decode( $contents, true );

		return is_array( $data ) && ! empty( $data['name'] ) ? (string) $data['name'] : null;
	}
}
