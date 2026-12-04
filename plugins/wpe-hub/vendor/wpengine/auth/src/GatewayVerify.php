<?php
/**
 * Verification primitives for ai-gateway-signed JWTs.
 *
 * Crypto only ever signs (the site's own oauth-ext client
 * assertions); this class adds the verify-side primitives needed to trust a
 * JWT *minted by ai-gateway* — Ed25519 signature verification via JWKS, HMAC
 * verification, and claim validation. Kept as a separate class so
 * Crypto's existing sign-only surface is untouched.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class GatewayVerify
 */
class GatewayVerify {

	/**
	 * Clock-skew leeway applied to exp/nbf checks, in seconds. A named,
	 * documented placeholder — the exact value is an open question, to be
	 * reviewed jointly with the token TTL.
	 *
	 * @var int
	 */
	const CLOCK_SKEW_LEEWAY_SECONDS = 30;

	/**
	 * Maximum accepted lifetime for gateway JWTs, in seconds.
	 *
	 * @var int
	 */
	const MAX_TOKEN_LIFETIME_SECONDS = 300;

	/**
	 * Verify the HMAC-SHA256 binding on a compact JWT against a site's own
	 * stored site_hmac_secret.
	 *
	 * This must run — and pass — before any JWKS fetch or signature
	 * verification is attempted: it is a cheap, local, constant-time check
	 * that rejects a spray of requests bearing a plausible-looking
	 * Authorization header but no knowledge of the site's actual secret,
	 * before that traffic can trigger a network round-trip or database
	 * write.
	 *
	 * @param string $jwt_compact      The compact JWT string (header.claims.signature).
	 * @param string $site_hmac_secret This site's own hex-encoded site_hmac_secret.
	 * @param string $provided_hmac    The value of the X-WPE-Ability-HMAC header.
	 *
	 * @return bool True if the HMAC matches.
	 */
	public function verify_hmac( string $jwt_compact, string $site_hmac_secret, string $provided_hmac ): bool {
		if ( '' === $site_hmac_secret || '' === $provided_hmac ) {
			return false;
		}

		$expected = hash_hmac( 'sha256', $jwt_compact, $site_hmac_secret );

		return hash_equals( $expected, $provided_hmac );
	}

	/**
	 * Parse a compact JWT into its header, claims, and raw signature.
	 *
	 * @param string $jwt_compact Compact JWT string.
	 *
	 * @return array{header: array<string, mixed>, claims: array<string, mixed>, signing_input: string, signature: string}|WP_Error
	 */
	public function parse( string $jwt_compact ) {
		$parts = explode( '.', $jwt_compact );

		if ( 3 !== count( $parts ) ) {
			return new WP_Error( 'wpe_auth_gateway_jwt_malformed', __( 'Token is not a well-formed compact JWT.', 'wpe-auth-core' ) );
		}

		list( $header_encoded, $claims_encoded, $signature_encoded ) = $parts;

		$header = $this->decode_json_segment( $header_encoded );
		$claims = $this->decode_json_segment( $claims_encoded );

		if ( is_wp_error( $header ) || is_wp_error( $claims ) ) {
			return new WP_Error( 'wpe_auth_gateway_jwt_malformed', __( 'Token header or claims are not valid JSON.', 'wpe-auth-core' ) );
		}

		$signature = $this->base64url_decode( $signature_encoded );

		if ( false === $signature ) {
			return new WP_Error( 'wpe_auth_gateway_jwt_malformed', __( 'Token signature segment is not valid base64url.', 'wpe-auth-core' ) );
		}

		return array(
			'header'        => $header,
			'claims'        => $claims,
			'signing_input' => $header_encoded . '.' . $claims_encoded,
			'signature'     => $signature,
		);
	}

	/**
	 * Verify an Ed25519 signature against a JWK.
	 *
	 * Signature verification is checked before any other claim is trusted —
	 * an attacker who cannot forge a signature learns nothing by crafting
	 * arbitrary claims.
	 *
	 * @param string               $signing_input The "header.claims" portion that was signed.
	 * @param string               $signature     Raw signature bytes.
	 * @param array<string, mixed> $jwk           JWK for the key identified by the token's kid.
	 *
	 * @return true|WP_Error
	 */
	public function verify_signature( string $signing_input, string $signature, array $jwk ) {
		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return new WP_Error( 'sodium_unavailable', __( 'PHP libsodium extension is required for EdDSA verification.', 'wpe-auth-core' ) );
		}

		if ( ! isset( $jwk['kty'], $jwk['crv'], $jwk['x'] ) || 'OKP' !== $jwk['kty'] || 'Ed25519' !== $jwk['crv'] ) {
			return new WP_Error( 'wpe_auth_gateway_jwk_unsupported', __( 'JWK is not a supported Ed25519 OKP key.', 'wpe-auth-core' ) );
		}

		$public_key = $this->base64url_decode( $jwk['x'] );

		if ( false === $public_key || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) ) {
			return new WP_Error( 'wpe_auth_gateway_jwk_invalid', __( 'JWK public key is malformed.', 'wpe-auth-core' ) );
		}

		try {
			$valid = sodium_crypto_sign_verify_detached( $signature, $signing_input, $public_key );
		} catch ( \SodiumException $e ) {
			return new WP_Error( 'wpe_auth_gateway_signature_verify_failed', __( 'Signature verification raised an error.', 'wpe-auth-core' ) );
		}

		if ( ! $valid ) {
			return new WP_Error( 'wpe_auth_gateway_signature_invalid', __( 'Token signature is invalid.', 'wpe-auth-core' ) );
		}

		return true;
	}

	/**
	 * Validate required integer iat/nbf/exp claims, their ordering and maximum
	 * lifetime, an exact `typ` match, and an exact `aud` match.
	 *
	 * The `typ` check happens before anything else here so a consent proof
	 * can never be accepted on the execution path (or vice versa) merely
	 * because it happens to carry a superset of the expected claims (both
	 * token purposes share one signing key).
	 *
	 * @param array<string, mixed> $claims       Decoded JWT claims.
	 * @param string               $expected_typ Exact required `typ` claim value.
	 * @param string               $expected_aud Exact required `aud` claim value (this site's client_id).
	 *
	 * @return true|WP_Error
	 */
	public function validate_claims( array $claims, string $expected_typ, string $expected_aud ) {
		if ( ! isset( $claims['typ'] ) || ! is_string( $claims['typ'] ) || ! hash_equals( $expected_typ, $claims['typ'] ) ) {
			return new WP_Error( 'wpe_auth_gateway_typ_mismatch', __( 'Token typ claim does not match the expected purpose.', 'wpe-auth-core' ) );
		}

		if ( ! isset( $claims['aud'] ) || ! is_string( $claims['aud'] ) || ! hash_equals( $expected_aud, $claims['aud'] ) ) {
			return new WP_Error( 'wpe_auth_gateway_aud_mismatch', __( 'Token aud claim does not match this site.', 'wpe-auth-core' ) );
		}

		if ( ! isset( $claims['iat'] ) || ! is_int( $claims['iat'] ) ) {
			return new WP_Error( 'wpe_auth_gateway_iat_invalid', __( 'Token iat claim is missing or invalid.', 'wpe-auth-core' ) );
		}

		if ( ! isset( $claims['nbf'] ) || ! is_int( $claims['nbf'] ) ) {
			return new WP_Error( 'wpe_auth_gateway_nbf_invalid', __( 'Token nbf claim is missing or invalid.', 'wpe-auth-core' ) );
		}

		if ( ! isset( $claims['exp'] ) || ! is_int( $claims['exp'] ) ) {
			return new WP_Error( 'wpe_auth_gateway_exp_invalid', __( 'Token exp claim is missing or invalid.', 'wpe-auth-core' ) );
		}

		return $this->validate_claim_time_window( $claims['iat'], $claims['nbf'], $claims['exp'] );
	}

	/**
	 * Validate the ordering, maximum lifetime, and current-time window of the
	 * already-type-checked iat/nbf/exp claims. Split out of validate_claims()
	 * to keep that method within the cognitive-complexity limit; the checks
	 * and their exact order are unchanged.
	 *
	 * @param int $iat Issued-at claim (validated as an integer by the caller).
	 * @param int $nbf Not-before claim (validated as an integer by the caller).
	 * @param int $exp Expiry claim (validated as an integer by the caller).
	 *
	 * @return true|WP_Error
	 */
	private function validate_claim_time_window( int $iat, int $nbf, int $exp ) {
		if ( $iat > $nbf || $nbf > $exp ) {
			return new WP_Error( 'wpe_auth_gateway_time_claims_invalid', __( 'Token time claims are not ordered correctly.', 'wpe-auth-core' ) );
		}

		if ( ( $exp - $iat ) > self::MAX_TOKEN_LIFETIME_SECONDS ) {
			return new WP_Error( 'wpe_auth_gateway_token_lifetime_exceeded', __( 'Token lifetime exceeds the allowed maximum.', 'wpe-auth-core' ) );
		}

		$now = time();
		if ( $iat > ( $now + self::CLOCK_SKEW_LEEWAY_SECONDS ) ) {
			return new WP_Error( 'wpe_auth_gateway_token_issued_in_future', __( 'Token was issued in the future.', 'wpe-auth-core' ) );
		}

		if ( $now < ( $nbf - self::CLOCK_SKEW_LEEWAY_SECONDS ) ) {
			return new WP_Error( 'wpe_auth_gateway_token_not_yet_valid', __( 'Token is not yet valid.', 'wpe-auth-core' ) );
		}

		if ( $now > ( $exp + self::CLOCK_SKEW_LEEWAY_SECONDS ) ) {
			return new WP_Error( 'wpe_auth_gateway_token_expired', __( 'Token has expired.', 'wpe-auth-core' ) );
		}

		return true;
	}

	/**
	 * Recompute a payload hash the same way ai-gateway does at mint time —
	 * SHA-256 over big-endian-length-prefixed (method, route, ability name,
	 * exact payload bytes), hex-encoded — and compare it in constant time
	 * against the token's `payload_hash` claim.
	 *
	 * Hashing raw, un-re-canonicalized bytes on both sides (rather than
	 * re-serializing parsed JSON) is deliberate: making independent Go and
	 * PHP implementations emit byte-identical output for the same logical
	 * JSON is a well-known source of subtle divergence.
	 *
	 * @param string $method       HTTP method, e.g. "GET" or "POST".
	 * @param string $route        The matched WordPress REST route pattern's path, e.g. "/wp-abilities/v1/abilities/foo/run".
	 * @param string $ability_name Ability name (empty for the list route).
	 * @param string $raw_payload  Exact payload bytes: raw body for POST, decoded input query value for GET/DELETE.
	 *
	 * @return string Lowercase hex SHA-256 digest.
	 */
	public function compute_payload_hash( string $method, string $route, string $ability_name, string $raw_payload ): string {
		$input  = $this->length_prefixed( $method );
		$input .= $this->length_prefixed( $route );
		$input .= $this->length_prefixed( $ability_name );
		$input .= $this->length_prefixed( $raw_payload );

		return hash( 'sha256', $input );
	}

	/**
	 * Big-endian uint32 length prefix followed by the raw bytes — mirrors
	 * abilitysigner.writeLengthPrefixed on the Go side exactly, so both
	 * implementations hash byte-identical input for the same logical call.
	 *
	 * @param string $value Raw bytes.
	 *
	 * @return string
	 */
	private function length_prefixed( string $value ): string {
		return pack( 'N', strlen( $value ) ) . $value;
	}

	/**
	 * Decode a base64url-encoded JSON segment.
	 *
	 * @param string $segment Base64url-encoded JSON.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	private function decode_json_segment( string $segment ) {
		$decoded = $this->base64url_decode( $segment );

		if ( false === $decoded ) {
			return new WP_Error( 'wpe_auth_gateway_jwt_malformed', __( 'Token segment is not valid base64url.', 'wpe-auth-core' ) );
		}

		$parsed = json_decode( $decoded, true );

		if ( ! is_array( $parsed ) ) {
			return new WP_Error( 'wpe_auth_gateway_jwt_malformed', __( 'Token segment is not valid JSON.', 'wpe-auth-core' ) );
		}

		return $parsed;
	}

	/**
	 * Decode URL-safe base64 without padding (RFC 4648 §5).
	 *
	 * @param string $data Base64url-encoded string.
	 *
	 * @return string|false Decoded bytes, or false on invalid input.
	 */
	private function base64url_decode( string $data ) {
		$padded = strtr( $data, '-_', '+/' );
		$mod4   = strlen( $padded ) % 4;

		if ( 0 !== $mod4 ) {
			$padded .= str_repeat( '=', 4 - $mod4 );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Base64url decoding for JWT/JWS (RFC 7515), not obfuscation.
		return base64_decode( $padded, true );
	}
}
