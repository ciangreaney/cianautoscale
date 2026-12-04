<?php
/**
 * Cryptographic operations for WPE Auth Core.
 *
 * Handles Ed25519 keypair generation and EdDSA JWT signing using PHP's
 * bundled libsodium extension. No third-party JWT libraries are used.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Crypto
 *
 * Provides keypair generation, public key extraction, and JWT creation/signing.
 */
class Crypto {

	/**
	 * JWT signing algorithm identifier.
	 *
	 * The oauth-ext authorization server accepts EdDSA for private_key_jwt
	 * client authentication.
	 *
	 * @var string
	 */
	const ALGORITHM = 'EdDSA';

	/**
	 * JWT assertion lifetime in seconds.
	 *
	 * @var int
	 */
	const ASSERTION_LIFETIME = 300;

	/**
	 * Generate an Ed25519 keypair via libsodium.
	 *
	 * The returned key material is raw bytes, not PEM:
	 * - private_key is the 64-byte sodium "secret key" (seed + public).
	 * - public_key is the 32-byte Ed25519 public key.
	 *
	 * @return array|WP_Error {
	 *     Keypair data on success, WP_Error on failure.
	 *
	 *     @type string $private_key Raw 64-byte sodium secret key.
	 *     @type string $public_key  Raw 32-byte Ed25519 public key.
	 *     @type string $algorithm   Signing algorithm (EdDSA).
	 * }
	 */
	public function generate_keypair() {
		if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
			return new WP_Error(
				'sodium_unavailable',
				__( 'PHP libsodium extension is required for Ed25519 keypair generation.', 'wpe-auth-core' )
			);
		}

		try {
			$keypair     = sodium_crypto_sign_keypair();
			$private_key = sodium_crypto_sign_secretkey( $keypair );
			$public_key  = sodium_crypto_sign_publickey( $keypair );
		} catch ( \SodiumException $e ) {
			return new WP_Error(
				'keypair_generation_failed',
				__( 'Failed to generate Ed25519 keypair.', 'wpe-auth-core' ),
				array( 'exception' => $e->getMessage() )
			);
		}

		return array(
			'private_key' => $private_key,
			'public_key'  => $public_key,
			'algorithm'   => self::ALGORITHM,
		);
	}

	/**
	 * Derive the Ed25519 public key from a stored secret key.
	 *
	 * @param string $private_key Raw 64-byte sodium secret key.
	 *
	 * @return string|WP_Error Raw 32-byte public key on success, WP_Error on failure.
	 */
	public function get_public_key( string $private_key ) {
		if ( ! function_exists( 'sodium_crypto_sign_publickey_from_secretkey' ) ) {
			return new WP_Error(
				'sodium_unavailable',
				__( 'PHP libsodium extension is required for Ed25519 key operations.', 'wpe-auth-core' )
			);
		}

		try {
			return sodium_crypto_sign_publickey_from_secretkey( $private_key );
		} catch ( \SodiumException $e ) {
			return new WP_Error(
				'invalid_private_key',
				__( 'The provided private key is invalid.', 'wpe-auth-core' ),
				array( 'exception' => $e->getMessage() )
			);
		}
	}

	/**
	 * Convert a raw Ed25519 public key to a JWK (RFC 7517 / RFC 8037)
	 * suitable for the Dynamic Client Registration `jwks` field.
	 *
	 * The kid is derived from the JWK thumbprint (RFC 7638 + RFC 8037 §2)
	 * so the same public key always yields the same identifier.
	 *
	 * @param string $public_key Raw 32-byte Ed25519 public key.
	 *
	 * @return array<string, string>|WP_Error JWK array on success, WP_Error on failure.
	 */
	public function public_key_to_jwk( string $public_key ) {
		if ( SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $public_key ) ) {
			return new WP_Error(
				'public_key_not_ed25519',
				__( 'Public key is not a valid Ed25519 key (expected 32 bytes).', 'wpe-auth-core' )
			);
		}

		$x = $this->base64url_encode( $public_key );

		// RFC 8037 §2 thumbprint: SHA-256 of the canonical JSON
		// {"crv":"Ed25519","kty":"OKP","x":"..."} (members in lexicographic
		// order, no whitespace).
		$thumbprint_input = '{"crv":"Ed25519","kty":"OKP","x":"' . $x . '"}';
		$kid              = $this->base64url_encode( hash( 'sha256', $thumbprint_input, true ) );

		return array(
			'kty' => 'OKP',
			'crv' => 'Ed25519',
			'x'   => $x,
			'alg' => self::ALGORITHM,
			'use' => 'sig',
			'kid' => $kid,
		);
	}

	/**
	 * Create a signed JWT assertion for authentication.
	 *
	 * @param string $client_id   The registered client identifier.
	 * @param string $key_id      The key identifier for the signing key.
	 * @param string $private_key Raw 64-byte sodium secret key.
	 * @param string $audience    The intended audience (token endpoint URL).
	 *
	 * @return string|WP_Error Signed JWT string on success, WP_Error on failure.
	 */
	public function create_assertion( string $client_id, string $key_id, string $private_key, string $audience ) {
		$now = time();

		$header = array(
			'alg' => self::ALGORITHM,
			'kid' => $key_id,
			'typ' => 'JWT',
		);

		$claims = array(
			'iss'      => $client_id,
			'sub'      => $client_id,
			'aud'      => $audience,
			'iat'      => $now,
			'exp'      => $now + self::ASSERTION_LIFETIME,
			'jti'      => wp_generate_uuid4(),
			'site_url' => Core::canonical_site_url(),
		);

		return $this->sign_jwt( $header, $claims, $private_key );
	}

	/**
	 * Sign a JWT with an Ed25519 secret key.
	 *
	 * @param array  $header      JWT header array.
	 * @param array  $claims      JWT claims (payload) array.
	 * @param string $private_key Raw 64-byte sodium secret key.
	 *
	 * @return string|WP_Error Signed JWT string on success, WP_Error on failure.
	 */
	public function sign_jwt( array $header, array $claims, string $private_key ) {
		if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
			return new WP_Error(
				'sodium_unavailable',
				__( 'PHP libsodium extension is required for EdDSA signing.', 'wpe-auth-core' )
			);
		}

		$header_json = wp_json_encode( $header );
		$claims_json = wp_json_encode( $claims );

		if ( false === $header_json || false === $claims_json ) {
			return new WP_Error(
				'jwt_encode_failed',
				__( 'Failed to JSON-encode JWT header or claims.', 'wpe-auth-core' )
			);
		}

		$header_encoded = $this->base64url_encode( $header_json );
		$claims_encoded = $this->base64url_encode( $claims_json );
		$signing_input  = $header_encoded . '.' . $claims_encoded;

		try {
			$signature = sodium_crypto_sign_detached( $signing_input, $private_key );
		} catch ( \SodiumException $e ) {
			return new WP_Error(
				'jwt_signing_failed',
				__( 'Failed to sign JWT with the provided private key.', 'wpe-auth-core' ),
				array( 'exception' => $e->getMessage() )
			);
		}

		$signature_encoded = $this->base64url_encode( $signature );

		return $signing_input . '.' . $signature_encoded;
	}

	/**
	 * Encode data using URL-safe base64.
	 *
	 * @param string $data Raw data to encode.
	 *
	 * @return string URL-safe base64 encoded string.
	 */
	public function base64url_encode( string $data ) {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64 encoding for JWT/JWS (RFC 7515), not obfuscation.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * Compute the HMAC-SHA256 fingerprint for a site URL.
	 *
	 * Keyed by AUTH_KEY so a naive search-replace copy tool that rewrites the
	 * stored URL cannot also recompute a valid fingerprint. Both the write path
	 * (registration) and the read path (token validation) must call this method
	 * rather than inlining hash_hmac() independently, so the formula can never
	 * drift between the two sides.
	 *
	 * @since 1.5.0
	 *
	 * @param string $url The canonical site URL to fingerprint.
	 *
	 * @return string HMAC-SHA256 hex digest of $url keyed by AUTH_KEY.
	 */
	public static function site_url_fingerprint( string $url ): string {
		return hash_hmac( 'sha256', $url, static::auth_key() );
	}

	/**
	 * Return the WordPress AUTH_KEY salt used as IKM for key derivation.
	 *
	 * Public so callers outside the crypto class (e.g. registration, token
	 * validation) can use the same safe constant-guard rather than reading
	 * AUTH_KEY directly. Returns an empty string when AUTH_KEY is undefined,
	 * which callers must treat as "unavailable."
	 *
	 * Overridable by test subclasses to simulate a missing AUTH_KEY without
	 * redefining a PHP constant.
	 *
	 * @since 1.1.0
	 *
	 * @return string AUTH_KEY value, or empty string if unavailable.
	 */
	public static function auth_key(): string {
		return defined( 'AUTH_KEY' ) ? AUTH_KEY : '';
	}

	/**
	 * Derive a cryptographic key from AUTH_KEY using HKDF-SHA256 (RFC 5869).
	 *
	 * HKDF provides cryptographically sound key derivation with domain separation.
	 * Different $info values produce independent keys from the same AUTH_KEY.
	 *
	 * @since 1.1.0
	 *
	 * @param string $info Context string for domain separation (e.g., 'wpe-auth-core-v2-encryption').
	 *
	 * @return string|false 32-byte derived key on success, false if AUTH_KEY unavailable.
	 */
	protected static function derive_key( string $info ) {
		$ikm = static::auth_key();

		if ( '' === $ikm ) {
			return false;
		}

		return hash_hkdf( 'sha256', $ikm, 32, $info );
	}

	/**
	 * Prefix used to identify legacy CBC v1 encrypted values.
	 *
	 * @var string
	 */
	const ENCRYPTED_PREFIX = '$wpe_encrypted$';

	/**
	 * Prefix used to identify GCM v2 encrypted private key values.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	const ENCRYPTED_PREFIX_V2 = '$wpe_encrypted_v2$';

	/**
	 * HKDF context string for GCM v2 key derivation.
	 *
	 * Used by derive_key() to produce domain-separated encryption keys.
	 * Do not modify — changing this breaks decryption of all stored GCM payloads.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	const HKDF_INFO_V2 = 'wpe-auth-core-v2-encryption';

	/**
	 * Prefix used to identify encrypted access token values.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	const ENCRYPTED_TOKEN_PREFIX = '$wpe_token_v1$';

	/**
	 * HKDF context string for access token encryption.
	 *
	 * Domain-separated from HKDF_INFO_V2 so private key and token encryption
	 * use independent derived keys even though they share AUTH_KEY as IKM.
	 * Do not modify — changing this invalidates all cached encrypted tokens.
	 *
	 * @since 1.1.0
	 *
	 * @var string
	 */
	const HKDF_INFO_TOKEN = 'wpe-auth-core-access-token-v1';

	/**
	 * Prefix used to identify encrypted site HMAC secret values.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	const ENCRYPTED_HMAC_SECRET_PREFIX = '$wpe_hmac_v1$';

	/**
	 * HKDF context string for site HMAC secret encryption.
	 *
	 * Domain-separated from HKDF_INFO_TOKEN so the HMAC secret and the access
	 * token — two independent secrets — never share a derived key or AEAD
	 * envelope, even though both use AUTH_KEY as IKM. Do not modify —
	 * changing this invalidates all encrypted HMAC secrets.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	const HKDF_INFO_HMAC_SECRET = 'wpe-auth-core-hmac-secret-v1';

	/**
	 * Encrypt a private key for storage in wp_options.
	 *
	 * Uses AES-256-GCM authenticated encryption with HKDF-derived keys.
	 * The encryption key is derived from AUTH_KEY (WordPress salt defined
	 * in wp-config.php), ensuring a database dump alone is not sufficient
	 * to recover the private key.
	 *
	 * @since 1.1.0
	 *
	 * @param string $plaintext Raw private key bytes.
	 *
	 * @return string|WP_Error Encrypted, base64-encoded string with prefix,
	 *                         or WP_Error if encryption is unavailable.
	 */
	public static function encrypt_private_key( string $plaintext ) {
		if ( '' === static::auth_key() ) {
			return new WP_Error(
				'wpe_auth_encryption_unavailable',
				__( 'AUTH_KEY is not defined or is empty in wp-config.php. Private key cannot be stored without encryption.', 'wpe-auth-core' )
			);
		}

		$result = self::perform_encryption_gcm( $plaintext );

		if ( false === $result ) {
			return new WP_Error(
				'wpe_auth_encryption_failed',
				__( 'Failed to encrypt private key. Check that the OpenSSL extension is available.', 'wpe-auth-core' )
			);
		}

		return $result;
	}

	/**
	 * Perform AES-256-GCM authenticated encryption (v2).
	 *
	 * GCM provides authenticated encryption (AEAD) in a single operation,
	 * preventing padding oracle attacks and ciphertext tampering. The
	 * authentication tag is appended to the ciphertext.
	 *
	 * Key derivation uses HKDF-SHA256 with domain separation, preventing
	 * related-key attacks if AUTH_KEY is reused for other purposes.
	 *
	 * @since 1.1.0
	 *
	 * @param string $plaintext The value to encrypt.
	 *
	 * @return string|false Encrypted, base64-encoded string with prefix on success, false on failure.
	 */
	private static function perform_encryption_gcm( string $plaintext ) {
		// Derive encryption key via HKDF with domain separation.
		$key = self::derive_key( self::HKDF_INFO_V2 );

		if ( false === $key ) {
			return false;
		}

		// GCM uses 12-byte (96-bit) nonces per NIST SP 800-38D §5.2.1.1 recommendation.
		try {
			$iv = random_bytes( 12 );
		} catch ( \Exception $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for CSRNG failures.
			error_log( 'wpe-auth-core: random_bytes failed (CSRNG unavailable): ' . $e->getMessage() );
			return false;
		}

		// Encrypt with AES-256-GCM and capture the authentication tag.
		$tag       = '';
		$encrypted = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );

		if ( false === $encrypted || 16 !== strlen( $tag ) ) {
			return false;
		}

		// Output format: IV (12 bytes) + ciphertext (variable) + tag (16 bytes).
		// Version is indicated by the string prefix ($wpe_encrypted_v2$).
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64 encoding for encrypted key storage, not obfuscation.
		return self::ENCRYPTED_PREFIX_V2 . base64_encode( $iv . $encrypted . $tag );
	}

	/**
	 * Decrypt a private key retrieved from wp_options.
	 *
	 * Expects AES-256-GCM v2 format ($wpe_encrypted_v2$ prefix). Returns empty
	 * string for any value without the prefix — forces re-registration rather
	 * than silently signing JWTs with an unencrypted key.
	 *
	 * @since 1.1.0
	 *
	 * @param string $stored The stored value from wp_options.
	 *
	 * @return string Raw private key bytes, or empty string on failure.
	 */
	public static function decrypt_private_key( string $stored ) {
		if ( '' === $stored ) {
			return '';
		}

		if ( 0 !== strpos( $stored, self::ENCRYPTED_PREFIX_V2 ) ) {
			// Reject non-GCM-v2 values rather than silently signing JWTs with an unencrypted key.
			if ( 0 === strpos( $stored, self::ENCRYPTED_PREFIX ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
				error_log( 'wpe-auth-core: Legacy CBC-encrypted private key found in wp_options; re-registration required to upgrade to GCM encryption.' );
			} else {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
				error_log( 'wpe-auth-core: Plaintext private key found in wp_options; AUTH_KEY may be unavailable or encryption failed. Re-registration required.' );
			}
			return '';
		}

		$payload = substr( $stored, strlen( self::ENCRYPTED_PREFIX_V2 ) );
		$result  = self::decrypt_gcm( $payload );

		if ( false === $result ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for decrypt failures.
			error_log( 'wpe-auth-core: Failed to decrypt private key' );
			return '';
		}

		return $result;
	}

	/**
	 * Decrypt an AES-256-GCM encrypted payload (v2).
	 *
	 * GCM authenticated decryption verifies the authentication tag before
	 * returning plaintext, preventing tampering and padding oracle attacks.
	 * Tag verification failure returns false (tampered or corrupted data).
	 *
	 * @since 1.1.0
	 *
	 * @param string $payload Base64-encoded payload (without $wpe_encrypted_v2$ prefix): IV + ciphertext + tag.
	 *
	 * @return string|false Decrypted string on success, false on failure or tampering.
	 */
	private static function decrypt_gcm( string $payload ) {
		// Derive the same encryption key used for encryption.
		$key = self::derive_key( self::HKDF_INFO_V2 );

		if ( false === $key ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Base64 decoding for encrypted key retrieval, not obfuscation.
		$data = base64_decode( $payload, true );

		// Minimum length: 12 (IV) + 1 (ciphertext) + 16 (tag) = 29 bytes.
		// Typical Ed25519 key: 12 + 64 + 16 = 92 bytes.
		if ( false === $data || strlen( $data ) < 29 ) {
			return false;
		}

		// Extract IV (first 12 bytes), tag (last 16 bytes), ciphertext (middle).
		$iv         = substr( $data, 0, 12 );
		$tag        = substr( $data, -16 );
		$ciphertext = substr( $data, 12, -16 );

		// Decrypt and verify authentication tag in one operation.
		// Returns false if tag verification fails (tampered data).
		$decrypted = openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );

		return ( false === $decrypted ) ? false : $decrypted;
	}

	/**
	 * Encrypt an access token for storage in a WordPress transient.
	 *
	 * Uses AES-256-GCM authenticated encryption with an HKDF-derived key
	 * that is domain-separated from the private key encryption key, ensuring
	 * that even with database or object-cache read access the token cannot
	 * be used without knowledge of AUTH_KEY.
	 *
	 * @since 1.1.0
	 *
	 * @param string $plaintext Raw access token string.
	 *
	 * @return string|WP_Error Encrypted, prefixed, base64-encoded string, or WP_Error on failure.
	 */
	public static function encrypt_token( string $plaintext ) {
		if ( '' === $plaintext ) {
			return new WP_Error(
				'wpe_auth_encryption_invalid_input',
				__( 'Cannot encrypt an empty access token.', 'wpe-auth-core' )
			);
		}

		if ( '' === static::auth_key() ) {
			return new WP_Error(
				'wpe_auth_encryption_unavailable',
				__( 'AUTH_KEY is not defined or is empty. Access token cannot be stored encrypted.', 'wpe-auth-core' )
			);
		}

		$result = static::perform_token_encryption( $plaintext );

		if ( false === $result ) {
			return new WP_Error(
				'wpe_auth_encryption_failed',
				__( 'Failed to encrypt access token. Check that the OpenSSL extension is available.', 'wpe-auth-core' )
			);
		}

		return $result;
	}

	/**
	 * Decrypt an access token retrieved from a WordPress transient.
	 *
	 * Returns an empty string on any failure (wrong format, AUTH_KEY mismatch,
	 * tampered ciphertext). Callers must treat an empty return as a cache miss
	 * and fetch a fresh token from the token endpoint.
	 *
	 * @since 1.1.0
	 *
	 * @param string $stored The stored value from the transient.
	 *
	 * @return string Decrypted access token, or empty string on failure.
	 */
	public static function decrypt_token( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}

		if ( 0 !== strpos( $stored, self::ENCRYPTED_TOKEN_PREFIX ) ) {
			// Plaintext or unknown format — discard; may pre-date encryption.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Unencrypted or unknown-format access token found in transient cache; discarding.' );
			return '';
		}

		$payload   = substr( $stored, strlen( self::ENCRYPTED_TOKEN_PREFIX ) );
		$decrypted = static::perform_token_decryption( $payload );

		return ( false === $decrypted ) ? '' : $decrypted;
	}

	/**
	 * Perform AES-256-GCM encryption for an access token.
	 *
	 * @param string $plaintext The access token to encrypt.
	 *
	 * @return string|false Encrypted, base64-encoded string with prefix on success, false on failure.
	 */
	protected static function perform_token_encryption( string $plaintext ) {
		$key = static::derive_key( self::HKDF_INFO_TOKEN );

		if ( false === $key ) {
			return false;
		}

		try {
			$iv = random_bytes( 12 );
		} catch ( \Exception $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for CSRNG failures.
			error_log( 'wpe-auth-core: random_bytes failed (CSRNG unavailable): ' . $e->getMessage() );
			return false;
		}

		$tag       = '';
		$encrypted = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );

		if ( false === $encrypted || 16 !== strlen( $tag ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64 encoding for encrypted token storage, not obfuscation.
		return self::ENCRYPTED_TOKEN_PREFIX . base64_encode( $iv . $encrypted . $tag );
	}

	/**
	 * Perform AES-256-GCM decryption for an access token.
	 *
	 * @param string $payload Base64-encoded payload (without prefix): IV + ciphertext + tag.
	 *
	 * @return string|false Decrypted access token on success, false on failure or tampering.
	 */
	protected static function perform_token_decryption( string $payload ) {
		$key = static::derive_key( self::HKDF_INFO_TOKEN );

		if ( false === $key ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant decryption failure.
			error_log( 'wpe-auth-core: Failed to derive token encryption key; cannot decrypt cached token.' );
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Base64 decoding for encrypted token retrieval, not obfuscation.
		$data = base64_decode( $payload, true );

		// Minimum: 12 (IV) + 1 (ciphertext) + 16 (tag) = 29 bytes.
		if ( false === $data || strlen( $data ) < 29 ) {
			return false;
		}

		$iv         = substr( $data, 0, 12 );
		$tag        = substr( $data, -16 );
		$ciphertext = substr( $data, 12, -16 );

		return openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
	}

	/**
	 * Encrypt the site HMAC secret for storage in wp_options.
	 *
	 * Uses AES-256-GCM with a key domain-separated (HKDF_INFO_HMAC_SECRET)
	 * from the access token key, so the two secrets never share a derived
	 * key or ciphertext format.
	 *
	 * @since 1.6.0
	 *
	 * @param string $plaintext Raw HMAC secret (lowercase hex).
	 *
	 * @return string|WP_Error Encrypted, prefixed, base64-encoded string, or WP_Error on failure.
	 */
	public static function encrypt_hmac_secret( string $plaintext ) {
		if ( '' === $plaintext ) {
			return new WP_Error(
				'wpe_auth_encryption_invalid_input',
				__( 'Cannot encrypt an empty HMAC secret.', 'wpe-auth-core' )
			);
		}

		if ( '' === static::auth_key() ) {
			return new WP_Error(
				'wpe_auth_encryption_unavailable',
				__( 'AUTH_KEY is not defined or is empty. HMAC secret cannot be stored encrypted.', 'wpe-auth-core' )
			);
		}

		$result = static::perform_hmac_secret_encryption( $plaintext );

		if ( false === $result ) {
			return new WP_Error(
				'wpe_auth_encryption_failed',
				__( 'Failed to encrypt HMAC secret. Check that the OpenSSL extension is available.', 'wpe-auth-core' )
			);
		}

		return $result;
	}

	/**
	 * Decrypt a site HMAC secret retrieved from wp_options.
	 *
	 * Returns an empty string on any failure (wrong format, AUTH_KEY mismatch,
	 * tampered ciphertext). Callers must treat an empty return as absent.
	 *
	 * @since 1.6.0
	 *
	 * @param string $stored The stored value from wp_options.
	 *
	 * @return string Decrypted HMAC secret, or empty string on failure.
	 */
	public static function decrypt_hmac_secret( string $stored ): string {
		if ( '' === $stored ) {
			return '';
		}

		if ( 0 !== strpos( $stored, self::ENCRYPTED_HMAC_SECRET_PREFIX ) ) {
			// Plaintext or unknown format — discard; may pre-date encryption.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Unencrypted or unknown-format HMAC secret found in wp_options; discarding.' );
			return '';
		}

		$payload   = substr( $stored, strlen( self::ENCRYPTED_HMAC_SECRET_PREFIX ) );
		$decrypted = static::perform_hmac_secret_decryption( $payload );

		return ( false === $decrypted ) ? '' : $decrypted;
	}

	/**
	 * Perform AES-256-GCM encryption for the site HMAC secret.
	 *
	 * @param string $plaintext The HMAC secret to encrypt.
	 *
	 * @return string|false Encrypted, base64-encoded string with prefix on success, false on failure.
	 */
	protected static function perform_hmac_secret_encryption( string $plaintext ) {
		$key = static::derive_key( self::HKDF_INFO_HMAC_SECRET );

		if ( false === $key ) {
			return false;
		}

		try {
			$iv = random_bytes( 12 );
		} catch ( \Exception $e ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for CSRNG failures.
			error_log( 'wpe-auth-core: random_bytes failed (CSRNG unavailable): ' . $e->getMessage() );
			return false;
		}

		$tag       = '';
		$encrypted = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );

		if ( false === $encrypted || 16 !== strlen( $tag ) ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Base64 encoding for encrypted secret storage, not obfuscation.
		return self::ENCRYPTED_HMAC_SECRET_PREFIX . base64_encode( $iv . $encrypted . $tag );
	}

	/**
	 * Perform AES-256-GCM decryption for the site HMAC secret.
	 *
	 * @param string $payload Base64-encoded payload (without prefix): IV + ciphertext + tag.
	 *
	 * @return string|false Decrypted HMAC secret on success, false on failure or tampering.
	 */
	protected static function perform_hmac_secret_decryption( string $payload ) {
		$key = static::derive_key( self::HKDF_INFO_HMAC_SECRET );

		if ( false === $key ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant decryption failure.
			error_log( 'wpe-auth-core: Failed to derive HMAC secret encryption key; cannot decrypt stored secret.' );
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Base64 decoding for encrypted secret retrieval, not obfuscation.
		$data = base64_decode( $payload, true );

		// Minimum: 12 (IV) + 1 (ciphertext) + 16 (tag) = 29 bytes.
		if ( false === $data || strlen( $data ) < 29 ) {
			return false;
		}

		$iv         = substr( $data, 0, 12 );
		$tag        = substr( $data, -16 );
		$ciphertext = substr( $data, 12, -16 );

		return openssl_decrypt( $ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
	}
}
