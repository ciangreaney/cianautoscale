<?php
/**
 * OAuth 2.0 Authorization Server Metadata (RFC 8414) discovery client.
 *
 * Fetches and caches the well-known metadata document for the configured
 * oauth-ext deployment so the plugin never hard-codes endpoint paths.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Discovery
 *
 * Lazily fetches /.well-known/oauth-authorization-server for a configured
 * issuer base URL and exposes the documented endpoint URLs.
 */
class Discovery {

	/**
	 * Discovery document path appended to the base URL.
	 *
	 * @var string
	 */
	const METADATA_PATH = '/.well-known/oauth-authorization-server';

	/**
	 * Transient key prefix for the cached metadata document.
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'wpe_auth_oauth_ext_discovery_';

	/**
	 * Cache lifetime for the metadata document, in seconds.
	 *
	 * @var int
	 */
	const CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * HTTP timeout for the metadata fetch, in seconds.
	 *
	 * @var int
	 */
	const HTTP_TIMEOUT = 10;

	/**
	 * Issuer base URL (no trailing slash). Example:
	 * "https://api.dev.sdp.wpesvc.net/oauth/public".
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * In-process cache for the parsed metadata document.
	 *
	 * @var array<string, mixed>|null
	 */
	private $metadata = null;

	/**
	 * Constructor.
	 *
	 * @param string $base_url Issuer base URL.
	 */
	public function __construct( string $base_url ) {
		$this->base_url = rtrim( $base_url, '/' );
	}

	/**
	 * Issuer base URL the discovery document was fetched from.
	 *
	 * @return string
	 */
	public function base_url(): string {
		return $this->base_url;
	}

	/**
	 * Authorization endpoint URL.
	 *
	 * @return string|WP_Error
	 */
	public function authorization_endpoint() {
		return $this->field( 'authorization_endpoint' );
	}

	/**
	 * Token endpoint URL.
	 *
	 * @return string|WP_Error
	 */
	public function token_endpoint() {
		return $this->field( 'token_endpoint' );
	}

	/**
	 * Dynamic Client Registration endpoint URL.
	 *
	 * @return string|WP_Error
	 */
	public function registration_endpoint() {
		return $this->field( 'registration_endpoint' );
	}

	/**
	 * JWKS URI for the authorization server.
	 *
	 * @return string|WP_Error
	 */
	public function jwks_uri() {
		return $this->field( 'jwks_uri' );
	}

	/**
	 * Issuer identifier as published by the authorization server.
	 *
	 * @return string|WP_Error
	 */
	public function issuer() {
		return $this->field( 'issuer' );
	}

	/**
	 * Force a re-fetch on the next access (and clear the persistent cache).
	 *
	 * @return void
	 */
	public function flush_cache() {
		$this->metadata = null;
		delete_transient( $this->transient_key() );
	}

	/**
	 * Endpoint paths derivable from the issuer base URL when oauth-ext
	 * omits them from the discovery document.
	 *
	 * Oauth-ext server bug (as of 2026-05-05): the published metadata at
	 * /.well-known/oauth-authorization-server only includes `issuer`,
	 * `token_endpoint`, `jwks_uri`, and the *_supported lists. It does
	 * NOT publish `authorization_endpoint` or `registration_endpoint`,
	 * even though it advertises `authorization_code` in
	 * grant_types_supported and supports RFC 7591 Dynamic Client
	 * Registration. The auth team's reference flow (app.rb) hardcodes
	 * "<base>/authorize" and "<base>/register"; we mirror those paths
	 * here so the connect flow works against the live server. Drop the
	 * fallback once the discovery document is fixed upstream.
	 *
	 * @var array<string, string>
	 */
	private const DERIVED_ENDPOINT_PATHS = array(
		'authorization_endpoint' => '/authorize',
		'registration_endpoint'  => '/register',
	);

	/**
	 * Endpoint field names that must be validated for same-origin.
	 *
	 * @var array<string>
	 */
	private const ENDPOINT_FIELDS = array(
		'authorization_endpoint',
		'token_endpoint',
		'registration_endpoint',
		'jwks_uri',
	);

	/**
	 * Look up a single field from the metadata document.
	 *
	 * Falls back to a base-URL-derived path for endpoints listed in
	 * DERIVED_ENDPOINT_PATHS when the published metadata omits them.
	 *
	 * @param string $key Field name.
	 *
	 * @return string|WP_Error
	 */
	private function field( string $key ) {
		$metadata = $this->load();

		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}

		if ( ! empty( $metadata[ $key ] ) && is_string( $metadata[ $key ] ) ) {
			$value = $metadata[ $key ];

			if ( in_array( $key, self::ENDPOINT_FIELDS, true ) ) {
				$validated = UrlValidator::validate_same_origin( $value, $this->base_url, $key );

				if ( is_wp_error( $validated ) ) {
					return $validated;
				}
			}

			return $value;
		}

		if ( isset( self::DERIVED_ENDPOINT_PATHS[ $key ] ) && '' !== $this->base_url ) {
			return $this->base_url . self::DERIVED_ENDPOINT_PATHS[ $key ];
		}

		return new WP_Error(
			'wpe_auth_discovery_missing_field',
			sprintf(
				/* translators: %s: missing metadata field name */
				__( 'oauth-ext discovery document is missing required field: %s', 'wpe-auth-core' ),
				$key
			)
		);
	}

	/**
	 * Load the metadata document, using the transient cache when warm.
	 *
	 * Re-validates the issuer claim even on cache hit to protect against
	 * poisoned transients (compromised admin, SQL injection in another
	 * plugin, object-cache backend bugs). If validation fails, the cache
	 * is flushed and the document is re-fetched.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function load() {
		if ( null !== $this->metadata ) {
			return $this->metadata;
		}

		$cached = get_transient( $this->transient_key() );

		if ( is_array( $cached ) && ! empty( $cached ) ) {
			// Re-validate issuer on cache hit to detect poisoned transients.
			$issuer_validation = $this->validate_issuer( $cached );

			if ( is_wp_error( $issuer_validation ) ) {
				// Cache is poisoned — flush and re-fetch.
				$this->flush_cache();
			} else {
				$this->metadata = $cached;
				return $this->metadata;
			}
		}

		$fetched = $this->fetch();

		if ( is_wp_error( $fetched ) ) {
			return $fetched;
		}

		set_transient( $this->transient_key(), $fetched, self::CACHE_TTL );
		$this->metadata = $fetched;

		return $this->metadata;
	}

	/**
	 * Fetch and parse the discovery document over HTTP.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function fetch() {
		if ( '' === $this->base_url ) {
			return new WP_Error(
				'wpe_auth_discovery_no_base_url',
				__( 'oauth-ext base URL is not configured.', 'wpe-auth-core' )
			);
		}

		$response = wp_remote_get(
			$this->base_url . self::METADATA_PATH,
			array(
				'timeout'   => self::HTTP_TIMEOUT,
				'sslverify' => true,
				'headers'   => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'wpe_auth_discovery_http_error',
				sprintf(
					/* translators: %s: underlying HTTP error message */
					__( 'oauth-ext discovery fetch failed: %s', 'wpe-auth-core' ),
					$response->get_error_message()
				)
			);
		}

		$status = wp_remote_retrieve_response_code( $response );

		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error(
				'wpe_auth_discovery_bad_status',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'oauth-ext discovery returned HTTP %d.', 'wpe-auth-core' ),
					$status
				)
			);
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) ) {
			return new WP_Error(
				'wpe_auth_discovery_bad_json',
				__( 'oauth-ext discovery response was not valid JSON.', 'wpe-auth-core' )
			);
		}

		$issuer_validation = $this->validate_issuer( $decoded );

		if ( is_wp_error( $issuer_validation ) ) {
			return $issuer_validation;
		}

		return $decoded;
	}

	/**
	 * Validate the issuer claim per RFC 8414.
	 *
	 * @param array<string, mixed> $metadata Parsed discovery document.
	 *
	 * @return true|WP_Error True if valid, WP_Error on mismatch.
	 */
	private function validate_issuer( array $metadata ) {
		if ( ! isset( $metadata['issuer'] ) || ! is_string( $metadata['issuer'] ) ) {
			return new WP_Error(
				'wpe_auth_discovery_missing_issuer',
				__( 'oauth-ext discovery document is missing the issuer claim.', 'wpe-auth-core' )
			);
		}

		$expected_issuer = rtrim( $this->base_url, '/' );
		$actual_issuer   = rtrim( $metadata['issuer'], '/' );

		if ( $expected_issuer !== $actual_issuer ) {
			return new WP_Error(
				'wpe_auth_discovery_issuer_mismatch',
				__( 'oauth-ext discovery issuer does not match the expected base URL.', 'wpe-auth-core' )
			);
		}

		return true;
	}

	/**
	 * Compute the transient key for the configured base URL.
	 *
	 * @return string
	 */
	private function transient_key(): string {
		return self::TRANSIENT_PREFIX . md5( $this->base_url );
	}
}
