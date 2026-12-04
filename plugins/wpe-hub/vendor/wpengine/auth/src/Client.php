<?php
/**
 * HTTP client for WPE Auth Core.
 *
 * Wraps wp_remote_post() / wp_remote_get() for the three remote systems
 * the plugin talks to:
 *   1. oauth-ext token endpoint (PKCE code exchange and client_credentials).
 *   2. oauth-ext registration endpoint (RFC 7591 Dynamic Client Registration).
 *   3. The WP Engine registration service site catalog (POST /sites).
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Client
 *
 * Thin HTTP wrapper. Endpoint URLs are passed in by the caller (resolved
 * from discovery or wp_options) so the client itself stays stateless.
 */
class Client {

	/**
	 * Timeout in seconds for registration / catalog requests.
	 *
	 * @var int
	 */
	const REGISTRATION_TIMEOUT = 30;

	/**
	 * Timeout in seconds for token requests.
	 *
	 * @var int
	 */
	const TOKEN_TIMEOUT = 10;

	/**
	 * Maximum length for error descriptions to prevent log bloat.
	 *
	 * @var int
	 */
	const MAX_ERROR_DESCRIPTION_LENGTH = 500;

	/**
	 * RFC 7521 client assertion type for private_key_jwt.
	 *
	 * @var string
	 */
	const CLIENT_ASSERTION_TYPE_JWT_BEARER = 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer';

	/**
	 * Site catalog base URL (no trailing slash).
	 *
	 * @var string
	 */
	private $catalog_base_url;

	/**
	 * Constructor.
	 *
	 * @param string $catalog_base_url Base URL for the registration site catalog.
	 */
	public function __construct( string $catalog_base_url ) {
		$this->catalog_base_url = rtrim( $catalog_base_url, '/' );
	}

	/**
	 * Return the configured site catalog base URL.
	 *
	 * @return string
	 */
	public function base_url(): string {
		return $this->catalog_base_url;
	}

	/**
	 * Exchange a PKCE authorization code for an access token at oauth-ext.
	 *
	 * The returned access_token is the "initial access token" used to
	 * authorize the subsequent Dynamic Client Registration call. No
	 * client_id is sent: oauth-ext's anonymous PKCE path is the bootstrap
	 * for DCR, and identity is established by the per-site client created
	 * in the next step.
	 *
	 * @param string $token_endpoint Token endpoint URL from discovery.
	 * @param string $code           Authorization code returned to the redirect URI.
	 * @param string $code_verifier  PKCE verifier matching the original challenge.
	 * @param string $redirect_uri   Same redirect_uri sent on /authorize.
	 *
	 * @return array|WP_Error Decoded token response, or WP_Error on failure.
	 */
	public function exchange_pkce_code( string $token_endpoint, string $code, string $code_verifier, string $redirect_uri ) {
		// Note: oauth-ext's /token returns 406 if Accept: application/json is set.
		// The response body is JSON regardless, so we omit the Accept header.
		$args = array(
			'timeout'   => self::TOKEN_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Content-Type' => 'application/x-www-form-urlencoded',
			),
			'body'      => array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'code_verifier' => $code_verifier,
				'redirect_uri'  => $redirect_uri,
			),
		);

		return $this->handle_response( wp_remote_post( $token_endpoint, $args ) );
	}

	/**
	 * Register a new client via Dynamic Client Registration (RFC 7591).
	 *
	 * @param string               $registration_endpoint Registration endpoint URL from discovery.
	 * @param string               $bootstrap_access_token Bearer token from the PKCE exchange.
	 * @param array<string, mixed> $body                  Registration metadata (jwks, redirect_uris, …).
	 *
	 * @return array|WP_Error Decoded registration response, or WP_Error on failure.
	 */
	public function register_dcr( string $registration_endpoint, string $bootstrap_access_token, array $body ) {
		$args = array(
			'timeout'   => self::REGISTRATION_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $bootstrap_access_token,
			),
			'body'      => wp_json_encode( $body ),
		);

		return $this->handle_response( wp_remote_post( $registration_endpoint, $args ) );
	}

	/**
	 * Request a client_credentials access token at oauth-ext using
	 * private_key_jwt client authentication.
	 *
	 * @param string $token_endpoint Token endpoint URL from discovery.
	 * @param string $client_id      Registered client identifier.
	 * @param string $assertion      Signed JWT client assertion.
	 * @param string $resource_uri   RFC 8707 resource indicator (sent as the `resource` form parameter).
	 * @param string $scope          Space-delimited scope string (may be empty).
	 *
	 * @return array|WP_Error Decoded token response, or WP_Error on failure.
	 */
	public function request_oauth_ext_token( string $token_endpoint, string $client_id, string $assertion, string $resource_uri, string $scope = '' ) {
		$body = array(
			'grant_type'            => 'client_credentials',
			'client_id'             => $client_id,
			'client_assertion_type' => self::CLIENT_ASSERTION_TYPE_JWT_BEARER,
			'client_assertion'      => $assertion,
		);

		if ( '' !== $resource_uri ) {
			$body['resource'] = $resource_uri;
		}

		if ( '' !== $scope ) {
			$body['scope'] = $scope;
		}

		// Note: oauth-ext's /token returns 406 if Accept: application/json is set.
		$args = array(
			'timeout'   => self::TOKEN_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Content-Type' => 'application/x-www-form-urlencoded',
			),
			'body'      => $body,
		);

		return $this->handle_response( wp_remote_post( $token_endpoint, $args ) );
	}

	/**
	 * POST /sites to register the install in the catalog.
	 *
	 * @param string               $access_token Bearer token from oauth-ext.
	 * @param string               $site_url     The WordPress site URL.
	 * @param string               $display_name Human-readable site title.
	 * @param string               $project_id   ai-gateway project ID this site belongs to.
	 * @param array<string, mixed> $site_info    Site environment data.
	 *
	 * @return array|WP_Error Decoded JSON response, or WP_Error on failure.
	 */
	public function register_site_with_catalog( string $access_token, string $site_url, string $display_name, string $project_id, array $site_info ) {
		$body = array(
			'site_url'     => $site_url,
			'display_name' => $display_name,
			'project_id'   => $project_id,
		);

		if ( ! empty( $site_info ) ) {
			$body['site_info'] = $site_info;
		}

		$args = array(
			'timeout'   => self::REGISTRATION_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $access_token,
			),
			'body'      => wp_json_encode( $body ),
		);

		return $this->handle_response( wp_remote_post( $this->catalog_base_url . '/sites', $args ) );
	}

	/**
	 * Revoke the site's oauth-ext client registration via RFC 7592 DELETE.
	 *
	 * Calls DELETE {registration_client_uri} authenticated with the
	 * registration_access_token. After this call the client can no longer mint
	 * new access tokens.
	 *
	 * @param string $registration_client_uri Full management URI returned at DCR time (wpe_auth_registration_client_uri).
	 * @param string $registration_access_token Plaintext RAT returned at DCR time (wpe_auth_registration_access_token, decrypted).
	 *
	 * @return true|WP_Error True on success (204 or 200), WP_Error on failure.
	 */
	public function revoke_oauth_ext_client( string $registration_client_uri, string $registration_access_token ) {
		$args = array(
			'method'    => 'DELETE',
			'timeout'   => self::TOKEN_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Authorization' => 'Bearer ' . $registration_access_token,
			),
		);

		$response = wp_remote_request( $registration_client_uri, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'http_request_failed',
				sprintf(
					/* translators: %s: error message from the HTTP request */
					__( 'HTTP request failed: %s', 'wpe-auth-core' ),
					$response->get_error_message()
				)
			);
		}

		$status = wp_remote_retrieve_response_code( $response );

		if ( 204 === $status || 200 === $status || 404 === $status ) {
			return true;
		}

		return $this->parse_error_body( $status, wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Notify the registration catalog that a site has been deregistered.
	 *
	 * Calls DELETE {catalog_base_url}/v1/sites/{client_id} with the site's own
	 * oauth-ext access token so the server flips the catalog row to revoked.
	 *
	 * This is the site self-service endpoint. The operator endpoint
	 * POST /registrations/{client_id}/deregister is gated on an Okta
	 * accounts:rw token, which a site never holds.
	 *
	 * 404 is treated as success: the row is already revoked, or was never
	 * created, and either way there is nothing left to deregister. That keeps
	 * a retry after a partial failure convergent.
	 *
	 * @since 1.8.0 Switched from the Okta-gated operator endpoint to the site
	 *               self-service DELETE, and returns true|WP_Error.
	 *
	 * @param string $access_token oauth-ext access token (JWT) authorising the caller.
	 * @param string $client_id    The oauth-ext client_id of the site being deregistered.
	 *
	 * @return true|WP_Error True once the catalog row is revoked, WP_Error on failure.
	 */
	public function deregister_site_catalog( string $access_token, string $client_id ) {
		$args = array(
			'method'    => 'DELETE',
			'timeout'   => self::REGISTRATION_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $access_token,
			),
		);

		$url = $this->catalog_base_url . '/v1/sites/' . rawurlencode( $client_id );

		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'http_request_failed',
				sprintf(
					/* translators: %s: error message from the HTTP request */
					__( 'HTTP request failed: %s', 'wpe-auth-core' ),
					$response->get_error_message()
				)
			);
		}

		$status = wp_remote_retrieve_response_code( $response );

		if ( 200 === $status || 204 === $status || 404 === $status ) {
			return true;
		}

		return $this->parse_error_body( $status, wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Fetch the list of projects an account owns from ai-gateway.
	 *
	 * @param string $gateway_base_url Base URL of ai-gateway (no trailing slash required).
	 * @param string $access_token     oauth-ext access token (JWT) authorising the caller.
	 *
	 * @return array|WP_Error Decoded JSON response, or WP_Error on failure.
	 */
	public function list_projects( string $gateway_base_url, string $access_token ) {
		$args = array(
			'timeout'   => self::TOKEN_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $access_token,
			),
		);

		$url = rtrim( $gateway_base_url, '/' ) . '/v1/projects';

		return $this->handle_response( wp_remote_get( $url, $args ) );
	}

	/**
	 * Create a new project for the authenticated account.
	 *
	 * @param string $gateway_base_url Base URL of ai-gateway (no trailing slash required).
	 * @param string $access_token     oauth-ext access token (JWT) authorising the caller.
	 * @param string $name             Project display name.
	 *
	 * @return array|WP_Error Decoded JSON response array on success, WP_Error on failure.
	 */
	public function create_project( string $gateway_base_url, string $access_token, string $name ) {
		$args = array(
			'method'    => 'POST',
			'timeout'   => self::TOKEN_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $access_token,
			),
			'body'      => wp_json_encode( array( 'name' => $name ) ),
		);

		$url = rtrim( $gateway_base_url, '/' ) . '/v1/projects';

		return $this->handle_response( wp_remote_post( $url, $args ) );
	}

	/**
	 * Refresh a registered site's metadata and optionally its ability catalog.
	 *
	 * @since 1.8.0
	 *
	 * @param string               $gateway_base_url Base URL of ai-gateway.
	 * @param string               $access_token     Site client_credentials access token.
	 * @param string               $client_id        Registered OAuth client identifier.
	 * @param array<string, mixed> $body             Heartbeat payload.
	 *
	 * @return array|WP_Error Decoded heartbeat response, or WP_Error on failure.
	 */
	public function heartbeat_site( string $gateway_base_url, string $access_token, string $client_id, array $body ) {
		$args = array(
			'method'    => 'POST',
			'timeout'   => self::REGISTRATION_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $access_token,
			),
			'body'      => wp_json_encode( $body ),
		);

		$url = rtrim( $gateway_base_url, '/' ) . '/v1/sites/' . rawurlencode( $client_id ) . '/heartbeat';

		return $this->handle_response( wp_remote_post( $url, $args ) );
	}

	/**
	 * Record a consent initiation for the "Connect WordPress Account" flow.
	 * Carries the display-only WP-side values to ai-gateway
	 * keyed by the step-1 state token, so console can render the confirmation
	 * screen after dereferencing by that token. This site's client_id is
	 * carried in the clear in the browser redirect (it is not a secret) — this
	 * call exists only to transport the display values server-to-server.
	 *
	 * @param string               $gateway_base_url Base URL of ai-gateway.
	 * @param string               $access_token     client_credentials access token for this site.
	 * @param array<string, mixed> $body             {state_token, wp_user_login?, wp_user_role?}. The display
	 *                                                values are shown on console's confirmation screen before any
	 *                                                identity binding exists — never used for authorization.
	 *
	 * @return array|WP_Error Decoded JSON ({expires_at}) on success, WP_Error on failure.
	 */
	public function record_consent_initiation( string $gateway_base_url, string $access_token, array $body ) {
		$args = array(
			'method'    => 'POST',
			'timeout'   => self::TOKEN_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $access_token,
			),
			'body'      => wp_json_encode( $body ),
		);

		$url = rtrim( $gateway_base_url, '/' ) . '/v1beta/wp-connect/consent-initiations';

		return $this->handle_response( wp_remote_post( $url, $args ) );
	}

	/**
	 * Record the "Connect WordPress Account" identity binding with ai-gateway.
	 * Authenticated with this
	 * site's own client_credentials token — the pending-intent correlation
	 * ai-gateway performs server-side is what prevents this call from being
	 * used to forge a binding for an identity that never actually consented.
	 *
	 * @param string               $gateway_base_url Base URL of ai-gateway.
	 * @param string               $access_token     client_credentials access token for this site.
	 * @param array<string, mixed> $body             {wpe_user_subject, wp_user_id, wp_user_login, wp_user_role, wp_user_registered_at, state_token}.
	 *
	 * @return array|WP_Error Decoded JSON response, or WP_Error on failure.
	 */
	public function record_wp_user_connection( string $gateway_base_url, string $access_token, array $body ) {
		$args = array(
			'method'    => 'POST',
			'timeout'   => self::REGISTRATION_TIMEOUT,
			'sslverify' => true,
			'headers'   => array(
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
				'Authorization' => 'Bearer ' . $access_token,
			),
			'body'      => wp_json_encode( $body ),
		);

		$url = rtrim( $gateway_base_url, '/' ) . '/v1beta/wp-connect/connections';

		return $this->handle_response( wp_remote_post( $url, $args ) );
	}

	/**
	 * Fetch ai-gateway's per-account JWKS document — deliberately
	 * unauthenticated, matching how any public JWKS endpoint works.
	 *
	 * @param string $jwks_url Fully-resolved per-account JWKS URL.
	 *
	 * @return array|WP_Error Decoded JSON ({keys: [...]}), or WP_Error on failure.
	 */
	public function fetch_jwks( string $jwks_url ) {
		$args = array(
			'timeout'   => self::TOKEN_TIMEOUT,
			'sslverify' => true,
			'headers'   => array( 'Accept' => 'application/json' ),
		);

		return $this->handle_response( wp_remote_get( $jwks_url, $args ) );
	}

	/**
	 * Parse an HTTP response and return decoded JSON or a WP_Error.
	 *
	 * @param array|WP_Error $response Response from wp_remote_post() or wp_remote_get().
	 *
	 * @return array|WP_Error Decoded JSON array on success, WP_Error on failure.
	 */
	private function handle_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'http_request_failed',
				sprintf(
					/* translators: %s: error message from the HTTP request */
					__( 'HTTP request failed: %s', 'wpe-auth-core' ),
					$response->get_error_message()
				)
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );

		if ( $status_code >= 200 && $status_code < 300 ) {
			return $this->parse_success_body( $body );
		}

		return $this->parse_error_body( $status_code, $body );
	}

	/**
	 * Parse a successful (2xx) response body as JSON.
	 *
	 * @param string $body Raw response body.
	 *
	 * @return array|WP_Error Decoded JSON array on success, WP_Error on failure.
	 */
	private function parse_success_body( string $body ) {
		if ( '' === $body ) {
			return array();
		}

		$decoded = json_decode( $body, true );

		if ( null === $decoded ) {
			return new WP_Error(
				'json_decode_failed',
				__( 'Failed to decode JSON response from auth service.', 'wpe-auth-core' )
			);
		}

		return $decoded;
	}

	/**
	 * Parse a non-2xx error response body and return a WP_Error.
	 *
	 * @param int    $status_code HTTP status code.
	 * @param string $body        Raw response body.
	 *
	 * @return WP_Error
	 */
	private function parse_error_body( int $status_code, string $body ) {
		$decoded = json_decode( $body, true );

		$error_field = is_array( $decoded ) && isset( $decoded['error'] ) ? $decoded['error'] : null;
		if ( is_string( $error_field ) ) {
			$error_code = $error_field;
		} elseif ( is_array( $error_field ) && isset( $error_field['message'] ) && is_string( $error_field['message'] ) ) {
			$error_code = $error_field['message'];
		} else {
			$error_code = '';
		}
		if ( is_array( $decoded ) && isset( $decoded['error_description'] ) && is_string( $decoded['error_description'] ) ) {
			$error_description = $decoded['error_description'];
		} elseif ( is_array( $decoded ) && isset( $decoded['message'] ) && is_string( $decoded['message'] ) ) {
			$error_description = $decoded['message'];
		} else {
			$error_description = '';
		}

		$error_data = array(
			'status_code' => $status_code,
		);

		if ( '' !== $error_code ) {
			$error_data['error'] = $this->truncate_string( $error_code, self::MAX_ERROR_DESCRIPTION_LENGTH );
		}

		if ( '' !== $error_description ) {
			$error_data['error_description'] = $this->truncate_string( $error_description, self::MAX_ERROR_DESCRIPTION_LENGTH );
		}

		$message = '' !== $error_code
			? $error_code
			: __( 'Unknown error', 'wpe-auth-core' );

		if ( '' !== $error_description ) {
			$message .= ': ' . $this->truncate_string( $error_description, self::MAX_ERROR_DESCRIPTION_LENGTH );
		}

		return new WP_Error(
			'auth_service_error',
			sprintf(
				/* translators: 1: HTTP status code, 2: error message from the auth service */
				__( 'Auth service returned HTTP %1$d: %2$s', 'wpe-auth-core' ),
				$status_code,
				$message
			),
			$error_data
		);
	}

	/**
	 * Truncate a string to a maximum length, appending ellipsis if truncated.
	 *
	 * @param string $value      The string to truncate.
	 * @param int    $max_length Maximum allowed length.
	 *
	 * @return string Truncated string.
	 */
	private function truncate_string( string $value, int $max_length ): string {
		if ( mb_strlen( $value ) <= $max_length ) {
			return $value;
		}

		return mb_substr( $value, 0, $max_length - 3 ) . '...';
	}
}
