<?php
/**
 * Agents — version-gated bootstrap loader.
 *
 * Each plugin that ships the Agents library autoloads this file via the
 * package's Composer `files` autoload entry. The loader records its bundled
 * version and path in a shared registry; the first loader to run hooks
 * `plugins_loaded` and defines the runtime constants from the highest-versioned
 * copy exactly once.
 *
 * Library classes themselves are loaded through Composer PSR-4 autoloading
 * (the `WPE\AI\Agents\` namespace maps to `src/`), so this loader only defines
 * the version/path constants — never class resolution. Unlike KB Sync, the
 * Agents library registers no hooks and runs no orchestrator: it is a passive
 * CRUD client whose entry points are constructed on demand by consumers.
 *
 * Multiple plugins autoload separate copies of this file from different paths,
 * so every global symbol is guarded against redeclaration.
 *
 * @package WPE\AI\Agents
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $GLOBALS['wpe_agents_registered'] ) ) {
	$GLOBALS['wpe_agents_registered'] = array();
}

if ( ! function_exists( 'wpe_agents_register' ) ) {

	/**
	 * Register a bundled copy of the Agents library.
	 *
	 * @param string $path    Absolute path to the directory containing this loader.
	 * @param string $version Semver version string from the VERSION file.
	 *
	 * @return void
	 */
	function wpe_agents_register( string $path, string $version ): void {
		$GLOBALS['wpe_agents_registered'][] = array(
			'path'    => rtrim( $path, '/' ),
			'version' => $version,
		);
	}
}

/*
 * Detect the version from the VERSION file adjacent to this loader and
 * register this copy automatically.
 */
$wpe_agents_loader_dir     = __DIR__;
$wpe_agents_loader_version = trim( (string) file_get_contents( $wpe_agents_loader_dir . '/VERSION' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local VERSION file.

if ( '' !== $wpe_agents_loader_version ) {
	wpe_agents_register( $wpe_agents_loader_dir, $wpe_agents_loader_version );
}

unset( $wpe_agents_loader_dir, $wpe_agents_loader_version );

/*
 * Only the first loader to run hooks plugins_loaded. The callback sorts all
 * registered copies by version and defines the runtime constants from the
 * winner. Priority -998 runs after wpe-auth-core (which loads at -999) so its
 * helper functions are already defined when a consumer first calls in.
 */
if ( ! function_exists( 'wpe_agents_define_highest' ) ) {

	/**
	 * Define the version/path constants from the highest-versioned copy.
	 *
	 * @return void
	 */
	function wpe_agents_define_highest(): void {
		if ( empty( $GLOBALS['wpe_agents_registered'] ) ) {
			return;
		}

		usort(
			$GLOBALS['wpe_agents_registered'],
			static function ( array $a, array $b ): int {
				return version_compare( $b['version'], $a['version'] );
			}
		);

		$winner = $GLOBALS['wpe_agents_registered'][0];

		if ( ! defined( 'WPE_AGENTS_VERSION' ) ) {
			define( 'WPE_AGENTS_VERSION', $winner['version'] );
			define( 'WPE_AGENTS_DIR', trailingslashit( $winner['path'] ) );
		}
	}

	add_action( 'plugins_loaded', 'wpe_agents_define_highest', -998 );
}
