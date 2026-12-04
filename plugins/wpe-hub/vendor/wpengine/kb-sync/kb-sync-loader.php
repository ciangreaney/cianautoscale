<?php
/**
 * KB Sync — version-gated bootstrap loader.
 *
 * Each plugin that ships the KB Sync library autoloads this file via the
 * package's Composer `files` autoload entry. The loader records its bundled
 * version and path in a shared registry; the first loader to run hooks
 * `plugins_loaded` and boots the highest-versioned copy exactly once.
 *
 * Library classes themselves are loaded through Composer PSR-4 autoloading
 * (the `WPE\AI\KnowledgeBase\Sync\` namespace maps to `src/`), so this loader
 * only guards initialisation — never class resolution.
 *
 * Multiple plugins autoload separate copies of this file from different
 * paths, so every global symbol is guarded against redeclaration.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $GLOBALS['wpe_kb_sync_registered'] ) ) {
	$GLOBALS['wpe_kb_sync_registered'] = array();
}

if ( ! function_exists( 'wpe_kb_sync_register' ) ) {

	/**
	 * Register a bundled copy of the KB Sync library.
	 *
	 * @param string $path    Absolute path to the directory containing this loader.
	 * @param string $version Semver version string from the VERSION file.
	 *
	 * @return void
	 */
	function wpe_kb_sync_register( string $path, string $version ): void {
		$GLOBALS['wpe_kb_sync_registered'][] = array(
			'path'    => rtrim( $path, '/' ),
			'version' => $version,
		);
	}
}

/*
 * Detect the version from the VERSION file adjacent to this loader and
 * register this copy automatically.
 */
$wpe_kb_sync_loader_dir     = __DIR__;
$wpe_kb_sync_loader_version = trim( (string) file_get_contents( $wpe_kb_sync_loader_dir . '/VERSION' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local VERSION file.

if ( '' !== $wpe_kb_sync_loader_version ) {
	wpe_kb_sync_register( $wpe_kb_sync_loader_dir, $wpe_kb_sync_loader_version );
}

unset( $wpe_kb_sync_loader_dir, $wpe_kb_sync_loader_version );

/*
 * Only the first loader to run hooks plugins_loaded. The callback sorts all
 * registered copies by version, defines the runtime constants from the winner,
 * and boots the orchestrator once. Priority -998 runs after wpe-auth-core
 * (which loads at -999) so its helper functions are already defined.
 */
if ( ! function_exists( 'wpe_kb_sync_boot_highest' ) ) {

	/**
	 * Boot the highest-versioned copy of the KB Sync library.
	 *
	 * @return void
	 */
	function wpe_kb_sync_boot_highest(): void {
		if ( empty( $GLOBALS['wpe_kb_sync_registered'] ) ) {
			return;
		}

		usort(
			$GLOBALS['wpe_kb_sync_registered'],
			static function ( array $a, array $b ): int {
				return version_compare( $b['version'], $a['version'] );
			}
		);

		$winner = $GLOBALS['wpe_kb_sync_registered'][0];

		if ( ! defined( 'WPE_KB_SYNC_VERSION' ) ) {
			define( 'WPE_KB_SYNC_VERSION', $winner['version'] );
			define( 'WPE_KB_SYNC_DIR', trailingslashit( $winner['path'] ) );
		}

		/*
		 * The winning copy supplies the constants, but the classes come from
		 * whichever consumer's autoloader is registered — on a site mixing
		 * library versions the two can disagree. Boot only when the class is
		 * actually resolvable, so a mismatch degrades to "not booted" instead of
		 * a fatal on every request.
		 */
		if ( class_exists( '\WPE\AI\KnowledgeBase\Sync\Plugin' ) ) {
			\WPE\AI\KnowledgeBase\Sync\Plugin::instance()->boot();
		}
	}

	add_action( 'plugins_loaded', 'wpe_kb_sync_boot_highest', -998 );
}
