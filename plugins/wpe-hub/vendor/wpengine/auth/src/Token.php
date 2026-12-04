<?php
/**
 * Token management and caching for WPE Auth Core.
 *
 * Mints and caches client_credentials access tokens from oauth-ext using
 * private_key_jwt client authentication.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Token
 *
 * Manages access token lifecycle including caching via WordPress transients.
 */
class Token {

	/**
	 * Transient key for the cached access token.
	 *
	 * @var string
	 */
	const TRANSIENT_KEY = 'wpe_auth_access_token';

	/**
	 * Option recording which spelling of the WordPress site scope this site's
	 * oauth-ext client is actually registered for.
	 *
	 * A client only ever receives the scopes its registration record grants:
	 * asking the token endpoint for a scope the client was not registered with
	 * yields a token without the site scope (or an `invalid_scope` error), and
	 * ai-gateway rejects such a token with 403. Sites registered before the
	 * 1.6.0 rename hold a client registered for OAUTH_EXT_SCOPE_LEGACY, so the
	 * requested value has to follow the client, not the library version.
	 *
	 * Written at registration time, and learned on the first successful mint for
	 * clients that predate this option. Cleared with the rest of the
	 * per-client credentials by Core::clear_registration().
	 *
	 * @since 1.6.1
	 *
	 * @var string
	 */
	const CLIENT_SCOPE_OPTION = 'wpe_auth_client_scope';

	/**
	 * Object-cache key for the short-lived refresh mutex. Only effective with a
	 * persistent object cache (Redis/Memcached); without one wp_cache_add is
	 * per-process and provides no cross-worker exclusion.
	 *
	 * @var string
	 */
	const REFRESH_LOCK_KEY = 'wpe_auth_token_refresh_lock';

	/**
	 * TTL in seconds for the refresh mutex.
	 *
	 * @var int
	 */
	const LOCK_TTL = 10;

	/**
	 * Seconds before actual expiry to trigger a proactive refresh.
	 *
	 * @var int
	 */
	const REFRESH_BUFFER = 300;

	/**
	 * Maximum seconds past recorded expiry that a cached token may be
	 * returned as a fallback when the token endpoint is unreachable.
	 *
	 * Defense-in-depth: WordPress transients should expire on their own,
	 * but some object cache backends do not enforce TTL reliably.
	 *
	 * @var int
	 */
	const MAX_FALLBACK_AGE = 300;

	/**
	 * Crypto component for creating signed assertions.
	 *
	 * @var Crypto
	 */
	private $crypto;

	/**
	 * HTTP client for requesting tokens.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Discovery client for resolving the oauth-ext token endpoint.
	 *
	 * @var Discovery
	 */
	private $discovery;

	/**
	 * Constructor.
	 *
	 * @param Crypto    $crypto    Crypto component instance.
	 * @param Client    $client    HTTP client instance.
	 * @param Discovery $discovery Discovery client instance.
	 */
	public function __construct( Crypto $crypto, Client $client, Discovery $discovery ) {
		$this->crypto    = $crypto;
		$this->client    = $client;
		$this->discovery = $discovery;
	}

	/**
	 * Get a valid access token.
	 *
	 * @return string|WP_Error Access token string on success, WP_Error on failure.
	 */
	public function get_token() {
		$error = $this->enforce_valid_registration();

		if ( is_wp_error( $error ) ) {
			return $error;
		}

		$cached = $this->get_cached_token();

		if ( false !== $cached ) {
			$token = Crypto::decrypt_token( $cached );

			if ( '' !== $token ) {
				return $token;
			}

			delete_transient( self::TRANSIENT_KEY );
		}

		return $this->fetch_and_cache_token();
	}

	/**
	 * Clear the cached token.
	 *
	 * @return void
	 */
	public function clear_cache() {
		delete_transient( self::TRANSIENT_KEY );
	}

	/**
	 * Enforce that the site registration is still valid.
	 *
	 * Checks that the site is registered and that the stored site URL is
	 * internally consistent and matches the current canonical site URL.
	 *
	 * Three checks gate "still the original install":
	 *   1. wpe_auth_registered_site_url is an array with url and fingerprint strings.
	 *      Rejects any plaintext-string value from older installs.
	 *   2. HMAC fingerprint over stored['url'] matches stored['fingerprint'] —
	 *      catches naive search-replace copy tools that rewrite the url field
	 *      but cannot recompute the fingerprint.
	 *   3. Normalized canonical_site_url() equals normalized stored['url'] —
	 *      catches plain URL drift.
	 *
	 * Any failure wipes credentials via clear_registration() and returns
	 * wpe_auth_site_copied so the plugin UI prompts re-registration.
	 *
	 * @return true|WP_Error True if valid, WP_Error otherwise.
	 */
	public function enforce_valid_registration() {
		if ( ! get_option( 'wpe_auth_registered' ) ) {
			return new WP_Error(
				'wpe_auth_not_registered',
				__( 'Site is not registered with WP Engine services.', 'wpe-auth-core' )
			);
		}

		$stored = get_option( 'wpe_auth_registered_site_url', '' );

		// Check 1: expected array shape. Rejects plaintext-string values from older installs.
		if (
			! is_array( $stored )
			|| ! isset( $stored['url'], $stored['fingerprint'] )
			|| ! is_string( $stored['url'] )
			|| ! is_string( $stored['fingerprint'] )
		) {
			Core::clear_registration();
			$error = new WP_Error(
				'wpe_auth_site_copied',
				__( 'Stored site URL has an unexpected format. Credentials have been cleared. Please re-register.', 'wpe-auth-core' )
			);
			$this->surface_invalidation_message( $error );
			return $error;
		}

		// Check 2: fingerprint mismatch means either (a) the url field was rewritten
		// without recomputing the HMAC — characteristic of a naive search-replace copy
		// tool — or (b) AUTH_KEY changed (WP salt rotation), which produces a new HMAC
		// that cannot match the stored one. Both cases are indistinguishable and treated
		// identically: fail-closed and require re-registration.
		$expected_fingerprint = Crypto::site_url_fingerprint( $stored['url'] );
		if ( ! hash_equals( $expected_fingerprint, $stored['fingerprint'] ) ) {
			Core::clear_registration();
			$error = new WP_Error(
				'wpe_auth_site_copied',
				__( 'Connection reset for security. Your credentials were cleared because this site\'s fingerprint could not be verified. This can happen if the site was copied or cloned, or if WordPress security keys (salts) were recently rotated. Please click "Connect to WP Engine" to re-register this environment.', 'wpe-auth-core' )
			);
			$this->surface_invalidation_message( $error );
			return $error;
		}

		// Check 3: URL must still match what was registered.
		if (
			Core::normalize_url( Core::canonical_site_url() )
			!== Core::normalize_url( $stored['url'] )
		) {
			Core::clear_registration();
			$error = new WP_Error(
				'wpe_auth_site_copied',
				__( 'Site URL has changed since registration. Credentials have been cleared. Please re-register.', 'wpe-auth-core' )
			);
			$this->surface_invalidation_message( $error );
			return $error;
		}

		return true;
	}

	/**
	 * Persist a copy-detection message to the wpe_auth_copy_detected option.
	 *
	 * Written unconditionally — the Connector detects copies from non-admin
	 * REST/frontend contexts, and once credentials are wiped enforce_valid_registration()
	 * returns wpe_auth_not_registered instead of wpe_auth_site_copied, so the
	 * message can never be written retroactively. The value is a non-sensitive
	 * UI string cleared on successful re-registration.
	 *
	 * @param WP_Error $error The copy-detection error to surface.
	 *
	 * @return void
	 */
	private function surface_invalidation_message( WP_Error $error ): void {
		update_option( 'wpe_auth_copy_detected', $error->get_error_message(), false );
	}

	/**
	 * Request a new token, cache it, and update derived state.
	 *
	 * A wp_cache_add mutex reduces thundering herd when multiple PHP-FPM workers
	 * hit the refresh boundary simultaneously. Losing workers poll the transient
	 * cache 10 × 100 ms (1 s budget) before falling through; this covers typical
	 * OAuth token-endpoint latencies (300–1000 ms). After the poll, if the lock
	 * is still held by another worker (slow upstream), a final wp_cache_add is
	 * attempted. Workers that lose the retry do a last cache check and only call
	 * request_new_token() if the token is still absent — limiting (not eliminating)
	 * duplicate requests when the holder is slower than the 1 s poll window. The
	 * lock is held until after cache_token() writes the new token, preventing a
	 * race where another worker acquires the lock between the delete and the write.
	 *
	 * Note: wp_cache_add is per-process without a persistent object cache
	 * (Redis/Memcached); in that case the mutex is a no-op and all workers proceed
	 * independently.
	 *
	 * @return string|WP_Error Access token string on success, WP_Error on failure.
	 */
	private function fetch_and_cache_token() {
		$acquired = wp_cache_add( self::REFRESH_LOCK_KEY, 1, 'wpe-auth-core', self::LOCK_TTL );

		if ( ! $acquired ) {
			$token = $this->wait_for_peer_cached_token();
			if ( null !== $token ) {
				return $token;
			}

			// Retry acquiring in case the original holder crashed during the poll.
			$acquired = wp_cache_add( self::REFRESH_LOCK_KEY, 1, 'wpe-auth-core', self::LOCK_TTL );

			if ( ! $acquired ) {
				$token = $this->read_decrypted_cached_token();
				if ( null !== $token ) {
					return $token;
				}
			}
		}

		return $this->request_and_cache_new_token( $acquired );
	}

	/**
	 * Request a fresh token and persist it, releasing the refresh lock when held.
	 *
	 * @param bool $acquired Whether this worker acquired the refresh lock.
	 * @return string|WP_Error Access token string on success, WP_Error on failure.
	 */
	private function request_and_cache_new_token( bool $acquired ) {
		$result = $this->request_new_token();

		if ( is_wp_error( $result ) ) {
			$this->release_refresh_lock( $acquired );
			return $this->handle_token_error( $result );
		}

		// The token endpoint response is JSON-decoded, so access_token is mixed and
		// may be a non-string (e.g. false) on a malformed response. Reject anything
		// that is not a non-empty string here so get_token()'s string|WP_Error
		// contract holds for every caller — callers build "Bearer {$token}" and a
		// non-string would silently produce an opaque 401.
		if (
			! isset( $result['access_token'], $result['expires_in'] )
			|| ! is_string( $result['access_token'] )
			|| '' === $result['access_token']
		) {
			$this->release_refresh_lock( $acquired );
			return new WP_Error(
				'wpe_auth_invalid_token_response',
				__( 'Token response is missing or has a malformed access token.', 'wpe-auth-core' )
			);
		}

		// Cache the token BEFORE releasing the lock so no other worker can acquire
		// the lock in the window between the delete and the transient write.
		$this->cache_token( $result['access_token'], (int) $result['expires_in'] );
		$this->release_refresh_lock( $acquired );

		return $result['access_token'];
	}

	/**
	 * Drop the refresh mutex when this worker acquired it.
	 *
	 * @param bool $acquired Whether this worker holds the refresh lock.
	 * @return void
	 */
	private function release_refresh_lock( bool $acquired ): void {
		if ( $acquired ) {
			wp_cache_delete( self::REFRESH_LOCK_KEY, 'wpe-auth-core' );
		}
	}

	/**
	 * Poll the token cache while another worker holds the refresh lock.
	 *
	 * @return string|null Decrypted token when a peer finishes refresh, else null.
	 */
	private function wait_for_peer_cached_token(): ?string {
		for ( $i = 0; $i < 10; $i++ ) {
			$token = $this->read_decrypted_cached_token();
			if ( null !== $token ) {
				return $token;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rand_usleep -- Microsecond poll; no WP equivalent exists.
			usleep( 100000 );
		}

		return null;
	}

	/**
	 * Read and decrypt the cached token when present.
	 *
	 * @return string|null Token string, or null when absent or undecryptable.
	 */
	private function read_decrypted_cached_token(): ?string {
		$cached = $this->get_cached_token();
		if ( false === $cached ) {
			return null;
		}

		$token = Crypto::decrypt_token( $cached );

		return '' !== $token ? $token : null;
	}

	/**
	 * Handle a WP_Error from the token request, falling back to cache when possible.
	 *
	 * Returns a cached token only if it has not exceeded MAX_FALLBACK_AGE past
	 * its recorded expiry. This prevents returning arbitrarily stale tokens
	 * when object cache backends fail to enforce transient TTLs.
	 *
	 * @param WP_Error $error The error from request_new_token().
	 *
	 * @return string|WP_Error Cached token string or the original WP_Error.
	 */
	private function handle_token_error( WP_Error $error ) {
		$fallback   = get_transient( self::TRANSIENT_KEY );
		$envelope   = ( false !== $fallback ) ? json_decode( $fallback, true ) : null;
		$expires_at = ( is_array( $envelope ) && isset( $envelope['expires_at'] ) )
			? (int) $envelope['expires_at']
			: 0;

		if ( $expires_at <= 0 || time() > $expires_at + self::MAX_FALLBACK_AGE ) {
			delete_transient( self::TRANSIENT_KEY );
			return $error;
		}

		$token = isset( $envelope['token'] )
			? Crypto::decrypt_token( $envelope['token'] )
			: '';

		if ( '' === $token ) {
			delete_transient( self::TRANSIENT_KEY );
		}

		return ( '' !== $token ) ? $token : $error;
	}

	/**
	 * Return the encrypted cached value if still valid within the refresh buffer,
	 * or false if absent or nearing expiry.
	 *
	 * @return string|false Encrypted token string, or false if absent or nearing expiry.
	 */
	private function get_cached_token() {
		$cached = get_transient( self::TRANSIENT_KEY );

		if ( false === $cached ) {
			return false;
		}

		$envelope = json_decode( $cached, true );

		if ( ! is_array( $envelope ) || ! isset( $envelope['token'], $envelope['expires_at'] ) ) {
			// Old format or corrupted — discard.
			delete_transient( self::TRANSIENT_KEY );
			return false;
		}

		if ( ( time() + self::REFRESH_BUFFER ) >= (int) $envelope['expires_at'] ) {
			return false;
		}

		return $envelope['token'];
	}

	/**
	 * Request a fresh access token from oauth-ext.
	 *
	 * @return array|WP_Error Token response array on success, WP_Error on failure.
	 */
	private function request_new_token() {
		$token_endpoint = $this->discovery->token_endpoint();

		if ( is_wp_error( $token_endpoint ) ) {
			return $token_endpoint;
		}

		$client_id = (string) get_option( 'wpe_auth_client_id', '' );

		if ( '' === $client_id ) {
			return new WP_Error(
				'wpe_auth_missing_credentials',
				__( 'Missing client credentials. Please re-register the site.', 'wpe-auth-core' )
			);
		}

		return $this->mint_with_registered_scope( $client_id, $token_endpoint );
	}

	/**
	 * Mint a token under the scope this site's client is registered for.
	 *
	 * A client is granted only what its oauth-ext registration record allows, so
	 * the scope on the wire has to match that record rather than the library's
	 * canonical constant. Sites registered before the 1.6.0 rename hold a client
	 * registered for OAUTH_EXT_SCOPE_LEGACY; asking those for OAUTH_EXT_SCOPE
	 * comes back either as `invalid_scope` or as a token carrying no site scope
	 * at all, which ai-gateway then rejects with 403 for the token's whole
	 * lifetime. Both spellings are tried, the working one is recorded, and later
	 * refreshes go straight to it.
	 *
	 * Only a scope-shaped failure falls through to the next candidate: any other
	 * error (network, signature, revoked client) is returned as-is so it is not
	 * masked by a redundant retry. A token that carries no site scope under
	 * either spelling is still returned rather than converted into an error —
	 * it authenticates the non-gateway calls it authenticated before this
	 * fallback existed, so the fallback can only ever widen what works.
	 *
	 * @since 1.6.1
	 *
	 * @param string $client_id      Registered oauth-ext client identifier.
	 * @param string $token_endpoint Resolved oauth-ext token endpoint URL.
	 *
	 * @return array|WP_Error Token response array on success, WP_Error on failure.
	 */
	private function mint_with_registered_scope( string $client_id, string $token_endpoint ) {
		$last_error = null;
		$scopeless  = null;

		foreach ( $this->scope_candidates() as $scope ) {
			// A fresh assertion per attempt: create_assertion() mints a new jti
			// and iat, and a replayed assertion is rejected on its own merits.
			$assertion = $this->create_assertion( $client_id, $token_endpoint );

			if ( is_wp_error( $assertion ) ) {
				return $assertion;
			}

			$response = $this->client->request_oauth_ext_token(
				$token_endpoint,
				$client_id,
				$assertion,
				Core::OAUTH_EXT_RESOURCE,
				$scope
			);

			if ( is_wp_error( $response ) ) {
				if ( ! self::is_invalid_scope_error( $response ) ) {
					return $response;
				}

				$last_error = $response;
				continue;
			}

			$access_token = $response['access_token'] ?? null;

			if ( ! is_string( $access_token ) || '' === $access_token ) {
				// Malformed response. request_and_cache_new_token() rejects it;
				// retrying under another scope would not change its shape, and
				// nothing about the grant can be read from it to record.
				return $response;
			}

			if ( $this->grants_site_scope( $access_token ) ) {
				$this->remember_client_scope( $scope );

				return $response;
			}

			if ( null === $scopeless ) {
				$scopeless = $response;
			}
		}

		if ( null !== $scopeless ) {
			// Neither spelling produced a site scope, so this is not the rename:
			// the client's registration record itself grants no site scope. Hand
			// back the token — it is no worse than what the caller got before —
			// and log it, because ai-gateway will reject the token and the site
			// needs to re-register.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging: the only signal that a site's client record grants no site scope.
			error_log( 'wpe-auth-core: oauth-ext issued a token carrying no WordPress site scope under either spelling; ai-gateway will reject it until the site re-registers.' );

			return $scopeless;
		}

		// Unreachable with an empty error: scope_candidates() is never empty, so
		// the loop either returned or recorded a failure on its last pass.
		return $last_error ?? new WP_Error(
			'wpe_auth_token_missing_site_scope',
			__( 'Could not obtain an access token carrying the WordPress site scope.', 'wpe-auth-core' )
		);
	}

	/**
	 * Scopes to request at the token endpoint, in the order to try them.
	 *
	 * The recorded scope goes first so a settled site makes exactly one request;
	 * the other spelling stays in the list so a site whose record is stale (for
	 * example one re-registered by an older build) still recovers on its own.
	 *
	 * @since 1.6.1
	 *
	 * @return string[] Ordered, non-empty list of scope values.
	 */
	private function scope_candidates(): array {
		$candidates = array( Core::OAUTH_EXT_SCOPE, Core::OAUTH_EXT_SCOPE_LEGACY );

		if ( Core::OAUTH_EXT_SCOPE_LEGACY === (string) get_option( self::CLIENT_SCOPE_OPTION, '' ) ) {
			return array_reverse( $candidates );
		}

		return $candidates;
	}

	/**
	 * Record the scope the client actually minted under.
	 *
	 * @since 1.6.1
	 *
	 * @param string $scope The scope value that produced a usable token.
	 *
	 * @return void
	 */
	private function remember_client_scope( string $scope ): void {
		if ( (string) get_option( self::CLIENT_SCOPE_OPTION, '' ) === $scope ) {
			return;
		}

		update_option( self::CLIENT_SCOPE_OPTION, $scope, false );

		if ( Core::OAUTH_EXT_SCOPE_LEGACY === $scope ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logged once per site (the value is then recorded) so support can size the set of clients still on the pre-URN scope.
			error_log( 'wpe-auth-core: oauth-ext client is registered for the pre-URN scope "' . Core::OAUTH_EXT_SCOPE_LEGACY . '"; requesting that spelling until the site re-registers.' );
		}
	}

	/**
	 * Whether a minted token carries a site scope ai-gateway will accept.
	 *
	 * A payload that cannot be decoded at all says nothing about the grant, so
	 * it resolves to true rather than spending a second request probing it.
	 *
	 * @since 1.6.1
	 *
	 * @param string $access_token The minted access token.
	 *
	 * @return bool True when the token carries either spelling of the site scope.
	 */
	private function grants_site_scope( string $access_token ): bool {
		$claims = $this->decode_claims( $access_token );

		if ( null === $claims ) {
			return true;
		}

		$granted = self::claimed_scopes( $claims );

		return in_array( Core::OAUTH_EXT_SCOPE, $granted, true )
			|| in_array( Core::OAUTH_EXT_SCOPE_LEGACY, $granted, true );
	}

	/**
	 * Scopes a verifier will read off the token, mirroring ai-gateway's
	 * precedence: the `scp` array when present, else space-separated `scope`.
	 *
	 * A payload with neither claim grants nothing, so an empty list is the
	 * correct answer rather than an unknown one.
	 *
	 * @since 1.6.1
	 *
	 * @param array<string, mixed> $claims Decoded JWT claims.
	 *
	 * @return string[] Granted scope values.
	 */
	private static function claimed_scopes( array $claims ): array {
		if ( isset( $claims['scp'] ) && is_array( $claims['scp'] ) ) {
			return array_values( array_filter( $claims['scp'], 'is_string' ) );
		}

		if ( isset( $claims['scope'] ) && is_string( $claims['scope'] ) ) {
			return array_values( array_filter( explode( ' ', $claims['scope'] ) ) );
		}

		return array();
	}

	/**
	 * Whether a token endpoint failure is the RFC 6749 `invalid_scope` error.
	 *
	 * @since 1.6.1
	 *
	 * @param WP_Error $error Error from the token endpoint.
	 *
	 * @return bool True when the request failed specifically on scope.
	 */
	private static function is_invalid_scope_error( WP_Error $error ): bool {
		if ( 'auth_service_error' !== $error->get_error_code() ) {
			return false;
		}

		$data = $error->get_error_data();

		return is_array( $data )
			&& isset( $data['error'] )
			&& is_string( $data['error'] )
			&& 'invalid_scope' === $data['error'];
	}

	/**
	 * Create a private_key_jwt client assertion targeted at oauth-ext.
	 *
	 * @param string $client_id      Registered oauth-ext client identifier.
	 * @param string $token_endpoint Audience: the oauth-ext token endpoint URL.
	 *
	 * @return string|WP_Error Signed JWT string on success, WP_Error on failure.
	 */
	private function create_assertion( string $client_id, string $token_endpoint ) {
		$key_id             = (string) get_option( 'wpe_auth_key_id', '' );
		$private_key_stored = (string) get_option( 'wpe_auth_private_key', '' );
		$private_key        = Crypto::decrypt_private_key( $private_key_stored );

		if ( '' === $key_id || '' === $private_key ) {
			return new WP_Error(
				'wpe_auth_missing_credentials',
				__( 'Missing client credentials. Please re-register the site.', 'wpe-auth-core' )
			);
		}

		return $this->crypto->create_assertion( $client_id, $key_id, $private_key, $token_endpoint );
	}

	/**
	 * Cache the access token and update derived state from its claims.
	 *
	 * @param string $token      The access token to cache.
	 * @param int    $expires_in Token lifetime in seconds.
	 *
	 * @return void
	 */
	private function cache_token( string $token, int $expires_in ) {
		$encrypted = Crypto::encrypt_token( $token );

		if ( is_wp_error( $encrypted ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for encryption failures.
			error_log( 'wpe-auth-core: Failed to encrypt access token: ' . $encrypted->get_error_message() );
		} else {
			$envelope = wp_json_encode(
				array(
					'token'      => $encrypted,
					'expires_at' => time() + $expires_in,
				)
			);
			if ( false !== $envelope ) {
				set_transient( self::TRANSIENT_KEY, $envelope, $expires_in );
			} else {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for serialization failures.
				error_log( 'wpe-auth-core: Failed to serialize token envelope for caching.' );
			}
		}

		$claims = $this->decode_claims( $token );

		if ( null !== $claims ) {
			$this->cache_account_id( $claims );
			$this->detect_new_scopes( $claims );
		}
	}

	/**
	 * Decode the JWT payload without signature verification.
	 *
	 * @param string $token JWT access token.
	 *
	 * @return array<string, mixed>|null Decoded claims, or null on parse failure.
	 */
	private function decode_claims( string $token ): ?array {
		$parts = explode( '.', $token );

		if ( 3 !== count( $parts ) ) {
			return null;
		}

		$padded  = strtr( $parts[1], '-_', '+/' );
		$padding = strlen( $padded ) % 4;

		if ( 0 !== $padding ) {
			$padded .= str_repeat( '=', 4 - $padding );
		}

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding JWT payload to read claims.
		$decoded = json_decode( base64_decode( $padded ), true );

		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Cache the account_id claim for the settings UI.
	 *
	 * @param array<string, mixed> $claims Decoded JWT claims.
	 *
	 * @return void
	 */
	private function cache_account_id( array $claims ) {
		$account_id = '';

		if ( isset( $claims['account_id'] ) && is_string( $claims['account_id'] ) ) {
			$account_id = $claims['account_id'];
		} elseif ( isset( $claims['wpe_account_id'] ) && is_string( $claims['wpe_account_id'] ) ) {
			$account_id = $claims['wpe_account_id'];
		}

		if ( '' !== $account_id ) {
			update_option( 'wpe_auth_account_id', $account_id, false );
		}
	}

	/**
	 * Detect new scopes in the token and fire an action when they appear.
	 *
	 * @param array<string, mixed> $claims Decoded JWT claims.
	 *
	 * @return void
	 */
	private function detect_new_scopes( array $claims ) {
		if ( ! isset( $claims['scope'] ) || ! is_string( $claims['scope'] ) ) {
			return;
		}

		$current_scopes = array_values( array_filter( explode( ' ', $claims['scope'] ) ) );

		if ( empty( $current_scopes ) ) {
			return;
		}

		$known_scopes = get_option( 'wpe_auth_known_scopes', array() );

		if ( ! is_array( $known_scopes ) ) {
			$known_scopes = array();
		}

		$new_scopes     = array_values( array_diff( $current_scopes, $known_scopes ) );
		$removed_scopes = array_values( array_diff( $known_scopes, $current_scopes ) );

		update_option( 'wpe_auth_known_scopes', $current_scopes, false );

		$scopes_to_undismiss = array_merge( $removed_scopes, $new_scopes );
		if ( ! empty( $scopes_to_undismiss ) ) {
			$dismissed = get_option( 'wpe_auth_dismissed_scopes', array() );

			if ( ! empty( $dismissed ) && is_array( $dismissed ) ) {
				$dismissed = array_values( array_diff( $dismissed, $scopes_to_undismiss ) );
				update_option( 'wpe_auth_dismissed_scopes', $dismissed, false );
			}
		}

		if ( ! empty( $new_scopes ) ) {
			/**
			 * Fires when new OAuth scopes are detected in the JWT access token.
			 *
			 * @param string[] $new_scopes     Scopes not previously known.
			 * @param string[] $current_scopes All scopes from the current token.
			 */
			do_action( 'wpe_auth_new_scopes_detected', $new_scopes, $current_scopes );
		}
	}
}
