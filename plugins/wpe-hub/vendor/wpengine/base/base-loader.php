<?php
/**
 * Power Base — version-gated bootstrap loader.
 *
 * Each plugin that ships the base library includes this file via
 * Composer's `files` autoload. The loader registers its bundled version and
 * path; the first loader to run hooks `plugins_loaded` at priority -999 to
 * require the highest-versioned copy.
 *
 * @package PowerBase
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $GLOBALS['power_base_registered'] ) ) {
	$GLOBALS['power_base_registered'] = array();
}

if ( ! function_exists( 'power_base_register' ) ) {

	/**
	 * Register a bundled copy of Power Base.
	 *
	 * @param string $path    Absolute path to the directory containing base.php.
	 * @param string $version Semver version string from the VERSION file.
	 *
	 * @return void
	 */
	function power_base_register( string $path, string $version ): void {
		$GLOBALS['power_base_registered'][] = array(
			'path'    => rtrim( $path, '/' ),
			'version' => $version,
		);
	}
}

$power_base_loader_dir     = __DIR__;
$power_base_loader_version = trim( (string) file_get_contents( $power_base_loader_dir . '/VERSION' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local VERSION file.

if ( '' !== $power_base_loader_version ) {
	power_base_register( $power_base_loader_dir, $power_base_loader_version );
}

unset( $power_base_loader_dir, $power_base_loader_version );

if ( ! function_exists( 'power_base_load_highest' ) ) {

	/**
	 * Load the highest-versioned copy of Power Base.
	 *
	 * Copies are registered by other plugins' bundled loaders, which may sit at
	 * any version and any path. A copy whose entry file is missing is skipped
	 * rather than required, so a renamed or half-deployed library degrades to
	 * "not loaded" instead of a fatal on every request — the failure mode that
	 * took sites down when `wpe-auth-core.php` became `auth.php`.
	 *
	 * @return void
	 */
	function power_base_load_highest(): void {
		if ( empty( $GLOBALS['power_base_registered'] ) ) {
			return;
		}

		usort(
			$GLOBALS['power_base_registered'],
			function ( $a, $b ) {
				$a_version = isset( $a['version'] ) ? (string) $a['version'] : '';
				$b_version = isset( $b['version'] ) ? (string) $b['version'] : '';

				return version_compare( $b_version, $a_version );
			}
		);

		foreach ( $GLOBALS['power_base_registered'] as $copy ) {
			if ( ! is_array( $copy ) || ! isset( $copy['path'] ) ) {
				continue;
			}

			$entry = rtrim( (string) $copy['path'], '/' ) . '/base.php';

			if ( is_readable( $entry ) ) {
				require_once $entry;

				return;
			}
		}
	}

	add_action( 'plugins_loaded', 'power_base_load_highest', -999 );
}
