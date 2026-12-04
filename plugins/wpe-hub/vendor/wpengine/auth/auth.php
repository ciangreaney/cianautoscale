<?php
/**
 * WPE Auth Core — shared authentication library.
 *
 * Provides JWT-based authentication against WP Engine services.
 * Multiple plugins can bundle a copy; the version-gated loader ensures
 * only the highest version initialises at runtime.
 *
 * @package WPE\AI\Auth
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WPE_AUTH_CORE_VERSION' ) ) {
	define( 'WPE_AUTH_CORE_VERSION', trim( (string) file_get_contents( __DIR__ . '/VERSION' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local VERSION file.
	define( 'WPE_AUTH_CORE_DIR', plugin_dir_path( __FILE__ ) );
	define( 'WPE_AUTH_CORE_URL', plugin_dir_url( __FILE__ ) );
}

require_once __DIR__ . '/src/legacy-aliases.php';
wpe_auth_core_register_autoload( __DIR__ );

// Guard on a bootstrap function, not WpeAuthCore: legacy-aliases registers the
// class name before this file reaches the helpers below.
if ( ! function_exists( 'wpe_auth_get_token' ) ) {
	/*
	 * Public convenience functions.
	 */

	/**
	 * Get a valid access token for the WP Engine API.
	 *
	 * @return string|WP_Error Access token string on success, WP_Error on failure.
	 */
	function wpe_auth_get_token() {
		return \WPE\AI\Auth\Core::instance()->token()->get_token();
	}

	if ( ! function_exists( 'wpe_auth_get_project_id' ) ) {

		/**
		 * Get the ai-gateway project ID this site is bound to.
		 *
		 * Set during the connect registration flow. Empty when the site
		 * has no project association.
		 *
		 * @return string The project ID, or an empty string when unset.
		 */
		function wpe_auth_get_project_id(): string {
			return sanitize_text_field( (string) get_option( 'wpe_auth_project_id', '' ) );
		}
	}

	if ( ! function_exists( 'wpe_auth_get_client_id' ) ) {

		/**
		 * Get this site's OAuth client ID.
		 *
		 * Set during site registration. Empty when the site is not registered.
		 *
		 * @return string The client ID, or an empty string when unset.
		 */
		function wpe_auth_get_client_id(): string {
			return sanitize_text_field( (string) get_option( 'wpe_auth_client_id', '' ) );
		}
	}

	if ( ! function_exists( 'wpe_auth_get_site_id' ) ) {

		/**
		 * Get this site's gateway-assigned stable site ID.
		 *
		 * Written at registration, from the `site_id` the site catalog returns,
		 * so a freshly connected site has it without a further round trip. Sites
		 * registered before stable IDs existed carry no value until their next
		 * `/v1/sites` lookup, which goes out by `client_id` and persists the ID
		 * the gateway answers with.
		 *
		 * Survives `client_id` rotation, but is not stable across an account
		 * move, so disconnecting clears it.
		 *
		 * @since 1.7.0
		 *
		 * @return string The site ID, or an empty string when unset.
		 */
		function wpe_auth_get_site_id(): string {
			return sanitize_text_field( (string) get_option( 'wpe_auth_site_id', '' ) );
		}
	}

	if ( ! function_exists( 'wpe_auth_build_user_agent' ) ) {

		/**
		 * Build a User-Agent string for AI gateway requests.
		 *
		 * @param string $plugin_slug    The full plugin slug including the wpe- prefix.
		 * @param string $plugin_version The plugin version (e.g. '1.0.0').
		 *
		 * @return string The formatted User-Agent string.
		 */
		function wpe_auth_build_user_agent( string $plugin_slug, string $plugin_version ): string {
			$wp_version = get_bloginfo( 'version' );
			$ua         = sprintf( '%s/%s wp/%s', $plugin_slug, $plugin_version, $wp_version );

			return preg_replace( '/[^\x21-\x7E ]/', '', $ua ) ?? $ua;
		}
	}

	if ( ! function_exists( 'wpe_auth_get_anonymous_user_id' ) ) {

		/**
		 * Returns a stable-per-visitor opaque identifier for anonymous visitors.
		 *
		 * @since 1.5.0
		 *
		 * @return string|WP_Error 32-char hex identifier, or WP_Error on failure.
		 */
		function wpe_auth_get_anonymous_user_id() {
			return \WPE\AI\Auth\Core::get_anonymous_user_id();
		}
	}

	if ( ! function_exists( 'wpe_auth_api_request' ) ) {

		/**
		 * Make an authenticated API request to a WP Engine service.
		 *
		 * @param string $url  The URL to send the request to.
		 * @param array  $args Optional. Request arguments for wp_remote_request().
		 *
		 * @return array|WP_Error Response array with 'status' and 'body' keys on success, WP_Error on failure.
		 */
		function wpe_auth_api_request( string $url, array $args = array() ) {
			static $is_retrying = false;

			$validated = \WPE\AI\Auth\UrlValidator::validate( $url, 'api_request' );

			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			$token = wpe_auth_get_token();

			if ( is_wp_error( $token ) ) {
				return $token;
			}

			if ( ! isset( $args['headers'] ) ) {
				$args['headers'] = array();
			}

			$args['headers']['Authorization'] = 'Bearer ' . $token;

			$project_id = wpe_auth_get_project_id();
			if ( '' !== $project_id && ! isset( $args['headers']['WPEngine-Project'] ) ) {
				$args['headers']['WPEngine-Project'] = $project_id;
			}

			$response = wp_remote_request( $url, $args );

			if ( is_wp_error( $response ) ) {
				$result = $response;
			} else {
				$status = wp_remote_retrieve_response_code( $response );
				$body   = json_decode( wp_remote_retrieve_body( $response ), true );

				if ( ( 401 === $status || 403 === $status ) && ! $is_retrying ) {
					\WPE\AI\Auth\Core::instance()->token()->clear_cache();

					$is_retrying = true;
					unset( $args['headers']['Authorization'] );

					$result      = wpe_auth_api_request( $url, $args );
					$is_retrying = false;
				} else {
					$result = array(
						'status' => $status,
						'body'   => $body,
					);
				}
			}

			return $result;
		}
	}

	if ( ! function_exists( 'wpe_auth_api_request_raw' ) ) {

		/**
		 * Make an authenticated API request and return the raw (non-JSON-decoded) response.
		 *
		 * @param string $url  The URL to send the request to.
		 * @param array  $args Optional. Request arguments for wp_remote_request().
		 *
		 * @return array|WP_Error Response array with 'status', 'body', and 'content_type' keys on success, WP_Error on failure.
		 */
		function wpe_auth_api_request_raw( string $url, array $args = array() ) {
			static $is_retrying = false;

			$validated = \WPE\AI\Auth\UrlValidator::validate( $url, 'api_request' );

			if ( is_wp_error( $validated ) ) {
				return $validated;
			}

			$token = wpe_auth_get_token();

			if ( is_wp_error( $token ) ) {
				return $token;
			}

			if ( ! isset( $args['headers'] ) ) {
				$args['headers'] = array();
			}

			$args['headers']['Authorization'] = 'Bearer ' . $token;

			$project_id = wpe_auth_get_project_id();
			if ( '' !== $project_id && ! isset( $args['headers']['WPEngine-Project'] ) ) {
				$args['headers']['WPEngine-Project'] = $project_id;
			}

			$response = wp_remote_request( $url, $args );

			if ( is_wp_error( $response ) ) {
				$result = $response;
			} else {
				$status = wp_remote_retrieve_response_code( $response );

				if ( ( 401 === $status || 403 === $status ) && ! $is_retrying ) {
					\WPE\AI\Auth\Core::instance()->token()->clear_cache();

					$is_retrying = true;
					unset( $args['headers']['Authorization'] );

					$result      = wpe_auth_api_request_raw( $url, $args );
					$is_retrying = false;
				} else {
					$result = array(
						'status'       => $status,
						'body'         => wp_remote_retrieve_body( $response ),
						'content_type' => wp_remote_retrieve_header( $response, 'content-type' ),
					);
				}
			}

			return $result;
		}
	}

	if ( ! function_exists( 'wpe_auth_is_connected' ) ) {

		/**
		 * Check whether the site is registered with WP Engine services.
		 *
		 * @return bool True if registered, false otherwise.
		 */
		function wpe_auth_is_connected() {
			$is_registered = (bool) get_option( 'wpe_auth_registered', false );
			$client_id     = get_option( 'wpe_auth_client_id', '' );

			return $is_registered && ! empty( $client_id );
		}
	}

	if ( ! function_exists( 'wpe_auth_send_heartbeat' ) ) {

		/**
		 * Validate outbound site authentication and refresh remote metadata.
		 *
		 * Site information is collected automatically when omitted. Callers may
		 * additionally supply `abilities` and `plugin_status`.
		 *
		 * @since 1.8.0
		 *
		 * @param array<string, mixed> $payload Optional heartbeat payload.
		 * @return array<string, mixed>|WP_Error Validated heartbeat response, or WP_Error.
		 */
		function wpe_auth_send_heartbeat( array $payload = array() ) {
			return \WPE\AI\Auth\Core::instance()->heartbeat()->send( $payload );
		}
	}

	if ( ! function_exists( 'wpe_auth_force_ability_sync' ) ) {

		/**
		 * Force the current WordPress ability catalog to the gateway.
		 *
		 * @since 1.8.0
		 *
		 * @return array<string, mixed>|WP_Error Validated heartbeat response, or WP_Error.
		 */
		function wpe_auth_force_ability_sync() {
			return \WPE\AI\Auth\Core::instance()->heartbeat()->force_ability_sync();
		}
	}

	if ( ! function_exists( 'wpe_auth_mark_abilities_dirty' ) ) {

		/**
		 * Mark the WordPress ability catalog for deferred synchronization.
		 *
		 * @since 1.8.0
		 *
		 * @return void
		 */
		function wpe_auth_mark_abilities_dirty(): void {
			\WPE\AI\Auth\Core::instance()->heartbeat()->mark_abilities_dirty();
		}
	}

	if ( ! function_exists( 'wpe_auth_lifecycle_enqueue_install' ) ) {

		/**
		 * Enqueue a plugin_installed lifecycle event for delivery to ai-gateway.
		 *
		 * @param string $plugin_slug    Plugin slug, e.g. 'wpe-hub'.
		 * @param string $plugin_version Plugin version string, e.g. '0.1.0'.
		 */
		function wpe_auth_lifecycle_enqueue_install( string $plugin_slug, string $plugin_version ): void {
			\WPE\AI\Auth\LifecycleBuffer::enqueue_install( $plugin_slug, $plugin_version );
		}
	}

	add_action(
		'wpe_auth_after_registration',
		array( \WPE\AI\Auth\LifecycleBuffer::class, 'flush' ),
		10
	);

	add_action(
		'plugins_loaded',
		static function () {
			\WPE\AI\Auth\Core::instance();
		},
		0
	);
}
