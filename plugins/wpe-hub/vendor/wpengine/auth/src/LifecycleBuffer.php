<?php
/**
 * Lifecycle event buffer.
 *
 * Buffers plugin_installed events in wp_options until the site successfully
 * registers with ai-gateway; on wpe_auth_after_registration the buffer is
 * flushed via wpe_auth_api_request() and cleared on a 2xx response.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Class LifecycleBuffer
 *
 * Per-plugin enqueue with a wp_options dedupe flag; flush on registration.
 */
class LifecycleBuffer {

	const OPTION_BUFFER        = 'wpe_auth_lifecycle_buffer';
	const OPTION_DEDUPE_PREFIX = 'wpe_';
	const OPTION_DEDUPE_SUFFIX = '_install_event_emitted';
	const LIFECYCLE_API_PATH   = '/v1/lifecycle-events';
	const MAX_BUFFER_EVENTS    = 50;

	/**
	 * Enqueue a `plugin_installed` event for the given plugin.
	 *
	 * No-op if the dedupe flag for this (site, plugin) is already set.
	 *
	 * @param string $plugin_slug    Full slug including the wpe- prefix.
	 * @param string $plugin_version Plugin semantic version.
	 *
	 * @return void
	 */
	public static function enqueue_install( string $plugin_slug, string $plugin_version ): void {
		$dedupe_key = self::dedupe_option_key( $plugin_slug );
		if ( (bool) get_option( $dedupe_key, false ) ) {
			return;
		}

		$buffer = self::load_buffer();
		if ( count( $buffer ) >= self::MAX_BUFFER_EVENTS ) {
			// Overflow protection; in practice a site has ~3 family plugins.
			array_shift( $buffer );
		}

		$buffer[] = array(
			'event_type'    => 'plugin_installed',
			'event_time'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'source_plugin' => $plugin_slug,
			'attributes'    => array(
				'plugin_version' => $plugin_version,
				'wp_version'     => (string) get_bloginfo( 'version' ),
				'php_version'    => PHP_VERSION,
				'multisite'      => is_multisite(),
			),
		);

		update_option( self::OPTION_BUFFER, $buffer, false );
		update_option( $dedupe_key, true, false );

		self::flush();
	}

	/**
	 * Flush the buffer to ai-gateway and clear it on 2xx.
	 *
	 * No-op when the buffer is empty or the site is not yet connected.
	 *
	 * @return void
	 */
	public static function flush(): void {
		$buffer = self::load_buffer();
		if ( empty( $buffer ) ) {
			return;
		}

		if ( ! function_exists( 'wpe_auth_is_connected' ) || ! wpe_auth_is_connected() ) {
			return;
		}

		$url      = rtrim( Core::gateway_url(), '/' ) . self::LIFECYCLE_API_PATH;
		$response = wpe_auth_api_request(
			$url,
			array(
				'method'  => 'POST',
				'timeout' => 10,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'events' => $buffer ) ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return;
		}

		$status = isset( $response['status'] ) ? (int) $response['status'] : 0;
		if ( $status >= 200 && $status < 300 ) {
			delete_option( self::OPTION_BUFFER );
		}
	}

	/**
	 * Delete all per-plugin dedupe flags written by enqueue_install().
	 *
	 * Called during uninstall so wp_options is left clean.
	 *
	 * @return void
	 */
	public static function clear_install_dedupes(): void {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( self::OPTION_DEDUPE_PREFIX ) . '%' . $wpdb->esc_like( self::OPTION_DEDUPE_SUFFIX )
			)
		);
	}

	/**
	 * Load the buffer option, coercing missing/non-array values to [].
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function load_buffer(): array {
		$buffer = get_option( self::OPTION_BUFFER, array() );
		return is_array( $buffer ) ? $buffer : array();
	}

	/**
	 * Build the per-plugin dedupe option key from a plugin slug.
	 *
	 * @param string $plugin_slug Plugin slug.
	 *
	 * @return string Dedupe option name.
	 */
	private static function dedupe_option_key( string $plugin_slug ): string {
		$normalized = preg_replace( '/[^a-z0-9]+/', '_', strtolower( $plugin_slug ) );
		return self::OPTION_DEDUPE_PREFIX . $normalized . self::OPTION_DEDUPE_SUFFIX;
	}
}
