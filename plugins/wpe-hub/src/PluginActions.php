<?php
/**
 * Hub extension install / activate / deactivate helpers for Overview REST routes.
 *
 * @package WPE\AI\Power
 */

declare( strict_types=1 );

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Shared extension lifecycle logic (formerly admin-ajax handlers).
 */
class PluginActions {

	/**
	 * Install and activate an allowlisted extension.
	 *
	 * @param string $slug Extension plugin directory slug.
	 * @return true|\WP_Error
	 */
	public static function install_and_activate( string $slug ) {
		$result = \Power_Base_Installer::install_and_activate( $slug );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Ensure WordPress's plugin-administration API is loaded.
	 *
	 * @return void
	 */
	public static function require_plugin_api(): void {
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}
}
