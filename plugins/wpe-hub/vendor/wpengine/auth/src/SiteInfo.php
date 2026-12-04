<?php
/**
 * WordPress site metadata collection for WPE Auth Core.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the site metadata sent during registration and heartbeats.
 *
 * @since 1.8.0
 */
class SiteInfo {

	/**
	 * Collect current WordPress environment information.
	 *
	 * @since 1.8.0
	 *
	 * @return array<string, mixed> Site environment data.
	 */
	public static function collect(): array {
		global $wpdb;

		$active_plugins = get_option( 'active_plugins', array() );
		if ( ! is_array( $active_plugins ) ) {
			$active_plugins = array();
		}

		return array(
			'site_name'           => get_bloginfo( 'name' ),
			'php_version'         => phpversion(),
			'wp_version'          => get_bloginfo( 'version' ),
			'ssl_valid'           => is_ssl(),
			'is_multisite'        => is_multisite(),
			'active_theme'        => get_template(),
			'active_plugin_count' => count( $active_plugins ),
			'active_plugins'      => array_values( array_map( 'strval', $active_plugins ) ),
			'locale'              => get_locale(),
			'server_software'     => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '',
			'db_version'          => $wpdb->db_version(),
			'memory_limit'        => defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '',
			'wp_debug'            => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'timezone'            => wp_timezone_string(),
		);
	}
}
