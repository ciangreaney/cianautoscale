<?php
/**
 * Load WpePluginUpdater during extension uninstall.
 *
 * Extensions no longer bundle the updater library; the Power hub owns the
 * canonical copy. Uninstall handlers fall back to a local vendor copy only when
 * upgrading from an older ZIP that still shipped updater.
 *
 * @package PowerBase
 */

declare( strict_types = 1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! function_exists( 'power_base_load_updater_for_uninstall' ) ) {

	/**
	 * Require WpePluginUpdater from the hub or a legacy local vendor copy.
	 *
	 * @param string $extension_dir Absolute path to the extension plugin root.
	 * @return void
	 */
	function power_base_load_updater_for_uninstall( string $extension_dir ): void {
		if ( class_exists( 'WpePluginUpdater', false ) ) {
			return;
		}

		$paths = array(
			WP_PLUGIN_DIR . '/wpe-hub/vendor/wpengine/updater/includes/class-wpe-plugin-updater.php',
			rtrim( $extension_dir, '/' ) . '/vendor/wpengine/updater/includes/class-wpe-plugin-updater.php',
		);

		foreach ( $paths as $path ) {
			if ( ! is_readable( $path ) ) {
				continue;
			}

			$remote = dirname( $path ) . '/class-wpe-plugin-updater-remote.php';
			if ( is_readable( $remote ) ) {
				require_once $remote;
			}

			require_once $path;
			return;
		}
	}
}
