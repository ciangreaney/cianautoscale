<?php
/**
 * Fetches and caches ai-gateway's per-account JWKS document.
 *
 * Both the account and the JWKS origin are resolved
 * locally (pinned compile-time gateway origin + the site's own stored
 * account_id), never from any token-supplied claim.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class GatewayJwks
 *
 * Mirrors Discovery's cached-fetch shape, but for a per-account
 * key set rather than a global well-known document.
 */
class GatewayJwks {

	/**
	 * Transient key prefix for the cached JWKS document.
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'wpe_auth_gateway_jwks_';

	/**
	 * Cache lifetime for the JWKS document, in seconds.
	 *
	 * Deliberately short: this is the bound on how quickly a key-level
	 * revocation actually takes
	 * effect. It must be comfortably *shorter* than the run token's own
	 * 5-minute TTL ("well within") — at 5 minutes flat a revoked
	 * key could keep verifying for a further full token lifetime after
	 * revocation, defeating the "effectively immediate" kill switch. 60s keeps
	 * the revocation window well inside the token TTL while adding at most one
	 * fetch per minute per account on the (HMAC-gated) authenticated path.
	 *
	 * @var int
	 */
	const CACHE_TTL = MINUTE_IN_SECONDS;

	/**
	 * HTTP client wrapper.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * In-process cache for the parsed JWKS document, keyed by account_id.
	 *
	 * JWKS entries come from an external, untrusted HTTP response, so the inner
	 * values are typed `mixed` rather than `string`; per-field types are only
	 * guaranteed after explicit validation (see find_key / verify_signature).
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private $keys_by_account = array();

	/**
	 * Constructor.
	 *
	 * @param Client $client HTTP client wrapper.
	 */
	public function __construct( Client $client ) {
		$this->client = $client;
	}

	/**
	 * Return the JWK matching $kid for this site's own account, or a
	 * WP_Error on any failure — including a network/fetch error, a
	 * non-2xx response, or a $kid that isn't present in the fetched key set.
	 *
	 * Every failure mode here is a hard verification failure by design: an
	 * unrecognized/revoked kid must never fall back to "no auth attempted",
	 * and a fetch failure must never fall back to a stale cache held past its
	 * TTL or to skipping verification altogether.
	 *
	 * @param string $account_id    WPE billing account ID this site belongs to.
	 * @param string $kid           Key ID from the token's JWT header.
	 * @param bool   $force_refresh When true, an unknown kid triggers one
	 *                              cache-bypassing re-fetch before it is treated
	 *                              as unrecognized. This is a fetch-amplification
	 *                              lever, so it must only be opted into by a
	 *                              caller that has already applied a strong,
	 *                              constant-time gate (the HMAC-verified
	 *                              execution path). Callers that are only
	 *                              authentication-gated (e.g. the consent
	 *                              callback, reachable by any logged-in user)
	 *                              must leave this false so an unknown kid cannot
	 *                              drive a re-fetch. Defaults to false.
	 *
	 * @return array<string, mixed>|WP_Error JWK array on success, WP_Error on failure.
	 */
	public function get_key( string $account_id, string $kid, bool $force_refresh = false ) {
		if ( '' === $account_id ) {
			return new WP_Error(
				'wpe_auth_gateway_jwks_no_account',
				__( 'Site has no configured account_id; cannot resolve JWKS.', 'wpe-auth-core' )
			);
		}

		$key = $this->find_key( $account_id, $kid, false );

		if ( ! is_wp_error( $key ) || ! $force_refresh ) {
			return $key;
		}

		// The kid was not in the cached key set. The gateway may have just
		// rotated (the new kid isn't cached yet) or briefly served an
		// incomplete/empty set that then got cached for the full TTL. Force one
		// fresh fetch, bypassing the cache, before treating the kid as truly
		// unrecognized — so a rotation or transient gateway blip cannot reject
		// otherwise-valid tokens for up to a full CACHE_TTL. This forced re-fetch
		// is opt-in ($force_refresh) precisely because it is a fetch-amplification
		// lever: only the HMAC-gated execution path enables it, so an
		// unauthenticated — or merely authenticated but unprivileged — caller
		// cannot drive the re-fetch.
		return $this->find_key( $account_id, $kid, true );
	}

	/**
	 * Look up a JWK by kid, optionally forcing a cache-bypassing re-fetch
	 * first.
	 *
	 * @param string $account_id    WPE billing account ID.
	 * @param string $kid           Key ID from the token's JWT header.
	 * @param bool   $force_refresh When true, flush the cache and re-fetch
	 *                              before searching.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function find_key( string $account_id, string $kid, bool $force_refresh ) {
		if ( $force_refresh ) {
			$this->flush_cache( $account_id );
		}

		$keys = $this->load( $account_id );

		if ( is_wp_error( $keys ) ) {
			return $keys;
		}

		foreach ( $keys as $key ) {
			if ( isset( $key['kid'] ) && is_string( $key['kid'] ) && hash_equals( $key['kid'], $kid ) ) {
				return $key;
			}
		}

		return new WP_Error(
			'wpe_auth_gateway_jwks_unknown_kid',
			__( 'Signing key id is not recognized for this account.', 'wpe-auth-core' )
		);
	}

	/**
	 * Force a re-fetch on the next access for one account.
	 *
	 * @param string $account_id WPE billing account ID.
	 *
	 * @return void
	 */
	public function flush_cache( string $account_id ) {
		unset( $this->keys_by_account[ $account_id ] );
		delete_transient( $this->transient_key( $account_id ) );
	}

	/**
	 * Load the JWKS keys array for an account, using the transient cache
	 * when warm.
	 *
	 * @param string $account_id WPE billing account ID.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function load( string $account_id ) {
		if ( isset( $this->keys_by_account[ $account_id ] ) ) {
			return $this->keys_by_account[ $account_id ];
		}

		$cached = get_transient( $this->transient_key( $account_id ) );

		if ( is_array( $cached ) ) {
			$this->keys_by_account[ $account_id ] = $cached;
			return $cached;
		}

		$fetched = $this->fetch( $account_id );

		if ( is_wp_error( $fetched ) ) {
			return $fetched;
		}

		set_transient( $this->transient_key( $account_id ), $fetched, self::CACHE_TTL );
		$this->keys_by_account[ $account_id ] = $fetched;

		return $fetched;
	}

	/**
	 * Fetch the JWKS document over HTTP for one account.
	 *
	 * The URL is composed from a pinned, compile-time ai-gateway origin
	 * (Core::gateway_url()) plus the locally-stored account_id — never
	 * from any token claim, so a forged token cannot redirect the verifier to
	 * an attacker-controlled key set.
	 *
	 * @param string $account_id WPE billing account ID.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function fetch( string $account_id ) {
		$url = rtrim( Core::gateway_url(), '/' ) . '/v1beta/accounts/' . rawurlencode( $account_id ) . '/jwks.json';

		$decoded = $this->client->fetch_jwks( $url );

		if ( is_wp_error( $decoded ) ) {
			return $decoded;
		}

		if ( ! isset( $decoded['keys'] ) || ! is_array( $decoded['keys'] ) ) {
			return new WP_Error(
				'wpe_auth_gateway_jwks_bad_response',
				__( 'ai-gateway JWKS response was missing the keys array.', 'wpe-auth-core' )
			);
		}

		return $decoded['keys'];
	}

	/**
	 * Compute the transient key for one account's cached JWKS.
	 *
	 * @param string $account_id WPE billing account ID.
	 *
	 * @return string
	 */
	private function transient_key( string $account_id ): string {
		return self::TRANSIENT_PREFIX . md5( $account_id );
	}
}
