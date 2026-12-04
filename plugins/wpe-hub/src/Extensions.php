<?php
/**
 * Discovery helpers for standalone Power extension plugins.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Class Extensions
 */
class Extensions {

	/**
	 * Extension plugin directory slug (legacy wpe-* deploy slug) => admin page slug.
	 *
	 * @return array<string, string>
	 */
	public static function extension_pages(): array {
		return array(
			'wpe-ai-connector' => 'power-connector-settings',
			'power-coworker'   => 'power-coworker',
			'wpe-ai-chatbot'   => 'power-chatbot',
			'power-labs'       => 'power-labs',
		);
	}

	/**
	 * Resolve a plugin basename from an extension slug.
	 *
	 * @param string $slug Extension directory slug.
	 * @return string
	 */
	public static function plugin_basename( string $slug ): string {
		return sanitize_key( $slug ) . '/' . sanitize_key( $slug ) . '.php';
	}

	/**
	 * Whether an extension plugin is installed on disk.
	 *
	 * @param string $slug Extension directory slug.
	 * @return bool
	 */
	public static function is_installed( string $slug ): bool {
		if ( self::is_active( $slug ) ) {
			return true;
		}

		return self::has_plugin_file( $slug );
	}

	/**
	 * Whether an extension plugin's bootstrap file is readable on disk.
	 *
	 * Unlike is_installed(), this never infers presence from the active_plugins
	 * option — callers that must not trust a stale entry (a restored backup or
	 * clone can list a plugin as active with no files) ask this directly.
	 *
	 * @since 0.15.0
	 *
	 * @param string $slug Extension directory slug.
	 * @return bool
	 */
	public static function has_plugin_file( string $slug ): bool {
		return is_readable( WP_PLUGIN_DIR . '/' . self::plugin_basename( $slug ) );
	}

	/**
	 * Whether an extension plugin is active.
	 *
	 * @param string $slug Extension directory slug.
	 * @return bool
	 */
	public static function is_active( string $slug ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( self::plugin_basename( $slug ) );
	}

	/**
	 * Return a discovery status slug for UI rendering.
	 *
	 * @param string $slug Extension directory slug.
	 * @return string One of: not_installed, inactive, active.
	 */
	public static function status( string $slug ): string {
		if ( ! self::is_installed( $slug ) ) {
			return 'not_installed';
		}

		return self::is_active( $slug ) ? 'active' : 'inactive';
	}

	/**
	 * URL to the Plugins screen filtered to the extension.
	 *
	 * @param string $slug Extension directory slug.
	 * @return string
	 */
	public static function plugins_screen_url( string $slug ): string {
		return admin_url( 'plugins.php?s=' . rawurlencode( $slug ) );
	}

	/**
	 * URL to an extension admin page when active.
	 *
	 * @param string $slug Extension directory slug.
	 * @return string Empty when inactive or page unknown.
	 */
	public static function admin_page_url( string $slug ): string {
		if ( ! self::is_active( $slug ) ) {
			return '';
		}

		if ( 'wpe-ai-connector' === $slug ) {
			return admin_url( 'options-connectors.php' );
		}

		$pages = self::extension_pages();
		if ( ! isset( $pages[ $slug ] ) ) {
			return '';
		}

		$page = (string) $pages[ $slug ];
		$url  = menu_page_url( $page, false );
		if ( '' !== $url ) {
			return $url;
		}

		return admin_url( 'admin.php?page=' . rawurlencode( $page ) );
	}
}
