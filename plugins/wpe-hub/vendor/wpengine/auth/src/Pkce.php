<?php
/**
 * PKCE (RFC 7636) helpers for WPE Auth Core.
 *
 * Generates code verifiers, derives S256 challenges, and produces opaque
 * state values for the OAuth 2.0 authorization-code flow against oauth-ext.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Class Pkce
 *
 * Static helpers for the Proof Key for Code Exchange flow.
 */
class Pkce {

	/**
	 * Verifier length in raw bytes before base64url encoding.
	 *
	 * RFC 7636 requires 43–128 characters of base64url output;
	 * 64 raw bytes encodes to 86 characters, well inside that range.
	 *
	 * @var int
	 */
	const VERIFIER_BYTES = 64;

	/**
	 * State token length in raw bytes before base64url encoding.
	 *
	 * @var int
	 */
	const STATE_BYTES = 32;

	/**
	 * Generate a cryptographically random PKCE code verifier.
	 *
	 * @return string Base64url-encoded verifier string (no padding).
	 */
	public static function generate_verifier(): string {
		return self::base64url_encode( random_bytes( self::VERIFIER_BYTES ) );
	}

	/**
	 * Derive an S256 code challenge from a verifier.
	 *
	 * @param string $verifier The PKCE code verifier.
	 *
	 * @return string Base64url-encoded SHA-256 digest of the verifier (no padding).
	 */
	public static function derive_challenge( string $verifier ): string {
		return self::base64url_encode( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * Generate a CSRF state token suitable for the authorization request.
	 *
	 * @return string Base64url-encoded random token (no padding).
	 */
	public static function generate_state(): string {
		return self::base64url_encode( random_bytes( self::STATE_BYTES ) );
	}

	/**
	 * URL-safe, unpadded base64 encoding (RFC 4648 §5).
	 *
	 * @param string $data Raw bytes to encode.
	 *
	 * @return string Base64url-encoded string.
	 */
	private static function base64url_encode( string $data ): string {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64url encoding for PKCE/JWT (RFC 7636/7515), not obfuscation.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
