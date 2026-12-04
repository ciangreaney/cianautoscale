<?php
/**
 * Main orchestrator for WPE Auth Core.
 *
 * Singleton that owns the crypto, discovery, client, token, register, and
 * connect sub-components. Any plugin can access them via Core::instance().
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Core
 *
 * Central orchestrator for the shared auth core library.
 */
class Core {

	/**
	 * Current plaintext keypair storage format. Bumped when the on-disk private key
	 * encoding changes. v2 = raw Ed25519 sodium secret key (64 bytes).
	 *
	 * Note: the encryption-at-rest envelope version is independent and is owned by
	 * the `$wpe_encrypted_v2$` prefix in Crypto — bumping this constant
	 * does NOT bump the encryption version.
	 *
	 * @see Crypto::ENCRYPTED_PREFIX_V2
	 *
	 * @var string
	 */
	const KEYPAIR_PLAINTEXT_VERSION = '2';

	/**
	 * Environment key used when none has been picked via the WPE Debug
	 * modal. Production is the safe default for shipped installs.
	 *
	 * @var string
	 */
	const DEFAULT_ENVIRONMENT = 'prd';

	/**
	 * RFC 8707 resource indicator sent on every client_credentials
	 * exchange. The same value is used in dev, stg, and prd.
	 *
	 * @var string
	 */
	const OAUTH_EXT_RESOURCE = 'urn:wpengine:registration';

	/**
	 * Scope requested on the connect leg and on every client_credentials
	 * exchange. The same value is used in dev, stg, and prd.
	 *
	 * An RFC 8141 URN — `urn:<namespace-identifier>:<namespace-specific-string>` —
	 * matching the shape of OAUTH_EXT_RESOURCE and of the Okta admin scope
	 * (`urn:wpengine:accounts:rw`).
	 *
	 * @since 1.6.0 Renamed from the pre-URN `wpengine:wordpress`
	 *              (OAUTH_EXT_SCOPE_LEGACY).
	 *
	 * @var string
	 */
	const OAUTH_EXT_SCOPE = 'urn:wpengine:wordpress';

	/**
	 * Pre-URN spelling of OAUTH_EXT_SCOPE.
	 *
	 * Sites registered by an earlier plugin build still hold tokens granted
	 * under this name, and ai-gateway keeps accepting it. Retained so a site
	 * can recognize its own historical scope (e.g. when reconciling
	 * `wpe_auth_known_scopes`) without hardcoding the string.
	 *
	 * @since 1.6.0
	 *
	 * @var string
	 */
	const OAUTH_EXT_SCOPE_LEGACY = 'wpengine:wordpress';

	/**
	 * Truncation length for derived user identifiers (32 hex chars = 128 bits).
	 * Per NIST SP 800-107 this is sufficient for collision resistance in a
	 * per-site namespace.
	 *
	 * @var int
	 */
	const HMAC_TRUNCATION_LENGTH = 32;

	/**
	 * Expected length of the per-site HMAC secret from the gateway, in hex chars.
	 * ai-gateway generates 32 random bytes and hex-encodes them (64 chars).
	 *
	 * @var int
	 */
	const HMAC_SECRET_HEX_LENGTH = 64;

	/**
	 * Cookie name for the anonymous visitor identifier.
	 *
	 * @var string
	 */
	const ANON_COOKIE_NAME = 'wpe_anon_id';

	/**
	 * Expected length of the anonymous visitor ID (16 random bytes → 32 hex chars).
	 *
	 * @var int
	 */
	const ANON_ID_LENGTH = 32;

	/**
	 * Default anonymous cookie lifetime in seconds (1 day).
	 * Filterable via 'wpe_auth_anon_cookie_expiry'.
	 *
	 * @var int
	 */
	const ANON_COOKIE_EXPIRY_SECONDS = 86400;

	/**
	 * Per-environment endpoint map. Test users pick one from the WPE
	 * Debug dropdown; the helpers below resolve URLs against the
	 * selected entry. Per-option URL overrides (set via wp-cli or
	 * docker compose seed) win over the env map so local development
	 * stacks can route the gateway to a docker hostname while still
	 * pointing oauth-ext at cloud dev.
	 *
	 * @return array<string, array{label: string, oauth_ext_base_url: string, gateway_url: string, catalog_url: string, console_url: string}>
	 */
	public static function environments() {
		return array(
			'prd' => array(
				'label'              => 'Production',
				'oauth_ext_base_url' => 'https://api.prd.sdp.wpesvc.net/oauth/public',
				'gateway_url'        => 'https://api.ai.wpengine.com',
				'catalog_url'        => 'https://console.ai.wpengine.com/api/v1/registration',
				'console_url'        => 'https://console.ai.wpengine.com',
			),
			'stg' => array(
				'label'              => 'Staging',
				'oauth_ext_base_url' => 'https://api.stg.sdp.wpesvc.net/oauth/public',
				'gateway_url'        => 'https://api.stg.bee.wpesvc.net',
				'catalog_url'        => 'https://console.stg.bee.wpesvc.net/api/v1/registration',
				'console_url'        => 'https://console.stg.bee.wpesvc.net',
			),
			'dev' => array(
				'label'              => 'Development',
				'oauth_ext_base_url' => 'https://api.dev.sdp.wpesvc.net/oauth/public',
				'gateway_url'        => 'https://api.dev.bee.wpesvc.net',
				'catalog_url'        => 'https://console.dev.bee.wpesvc.net/api/v1/registration',
				'console_url'        => 'https://console.dev.bee.wpesvc.net',
			),
		);
	}

	/**
	 * Active environment key. Falls back to DEFAULT_ENVIRONMENT when
	 * the stored value is unset or unknown.
	 *
	 * @return string
	 */
	public static function active_environment() {
		$stored = (string) get_option( 'wpe_auth_active_environment', '' );

		return isset( self::environments()[ $stored ] ) ? $stored : self::DEFAULT_ENVIRONMENT;
	}

	/**
	 * Return the canonical site URL, bypassing all WP filters.
	 *
	 * Reads the raw `siteurl` option directly, so multilingual plugins
	 * (WPML, TranslatePress, Polylang) and caching layers that filter
	 * `site_url` cannot produce a context-dependent value during auth
	 * and copy-detection checks.
	 *
	 * Note: this intentionally bypasses the WP_SITEURL wp-config constant
	 * as well as the filter. All five call sites (write, validate, JWT claim,
	 * POST body, DCR client_name) use this method, so copy-detection remains
	 * internally consistent even when WP_SITEURL diverges from the DB value.
	 *
	 * @since 1.5.0
	 *
	 * @return string The raw siteurl option value, or empty string if unset.
	 */
	public static function canonical_site_url(): string {
		return (string) get_option( 'siteurl', '' );
	}

	/**
	 * Normalize a URL for equality comparison.
	 *
	 * Lowercases scheme and host per RFC 3986, strips a single trailing slash.
	 * Scheme (http/https) and host prefix (www/apex) are treated as distinct.
	 *
	 * @since 1.5.0
	 *
	 * @param string $url URL to normalize.
	 * @return string Normalized URL, or empty string for empty input.
	 */
	public static function normalize_url( string $url ): string {
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			return $url;
		}

		$scheme = strtolower( $parts['scheme'] );
		$host   = strtolower( $parts['host'] );
		$port   = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path   = isset( $parts['path'] ) ? $parts['path'] : '';

		// Strip exactly one trailing slash from the path. "//" → "/", "/" → "".
		if ( '' !== $path && '/' === substr( $path, -1 ) ) {
			$path = substr( $path, 0, -1 );
		}

		$query    = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';

		return $scheme . '://' . $host . $port . $path . $query . $fragment;
	}

	/**
	 * Reads and decrypts the site HMAC secret from wp_options.
	 *
	 * Stored encrypted via Crypto::encrypt_hmac_secret() since 1.6.0; a
	 * value without the expected prefix (legacy plaintext, or decrypt failure)
	 * is treated as absent rather than used as-is.
	 *
	 * @since 1.6.0
	 *
	 * @return string 64-char hex string, or '' if absent, malformed, or undecryptable.
	 */
	public static function get_site_hmac_secret_hex(): string {
		$stored = get_option( 'wpe_auth_site_hmac_secret', '' );

		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}

		$secret_hex = Crypto::decrypt_hmac_secret( $stored );

		if ( self::HMAC_SECRET_HEX_LENGTH !== strlen( $secret_hex ) || ! ctype_xdigit( $secret_hex ) ) {
			return '';
		}

		return $secret_hex;
	}

	/**
	 * Derives an opaque, per-site user identifier from a raw input.
	 *
	 * Returns HMAC-SHA256(site_hmac_secret, raw_id) truncated to
	 * HMAC_TRUNCATION_LENGTH hex characters (128 bits). The raw input
	 * (e.g. a WordPress user ID) is never sent to the gateway.
	 *
	 * @since 1.5.0
	 *
	 * @param string $raw_id Raw identifier to derive from.
	 * @return string|WP_Error 32-char hex string, or WP_Error if the input is invalid or the secret is absent.
	 */
	public static function derive_user_id( string $raw_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		if ( '' === $raw_id ) {
			return new WP_Error(
				'raw_id_empty',
				__( 'Raw identifier must be a non-empty string.', 'wpe-auth-core' )
			);
		}

		$secret_hex = self::get_site_hmac_secret_hex();

		if ( '' === $secret_hex ) {
			return new WP_Error(
				'hmac_secret_missing',
				__( 'Site HMAC secret is not configured or is malformed. Re-register the site to provision one.', 'wpe-auth-core' )
			);
		}

		$secret = hex2bin( $secret_hex );

		// Logically unreachable: ctype_xdigit + even length guarantees hex2bin succeeds.
		// Guard kept to satisfy PHPStan level 8 (hex2bin returns string|false).
		if ( false === $secret ) {
			return new WP_Error(
				'hmac_secret_missing',
				__( 'Site HMAC secret is not configured or is malformed. Re-register the site to provision one.', 'wpe-auth-core' )
			);
		}

		return substr( hash_hmac( 'sha256', $raw_id, $secret ), 0, self::HMAC_TRUNCATION_LENGTH );
	}

	/**
	 * Memoized IP-fallback result for the current request.
	 *
	 * @var string|null
	 */
	private static $anon_id_cache = null;

	/**
	 * Returns a stable-per-visitor opaque identifier for anonymous (logged-out) users.
	 *
	 * Primary: cookie-backed random ID (32 hex chars), reused across requests.
	 * Fallback: HMAC-SHA256(site_hmac_secret, client_ip) when no cookie is present.
	 * Raw IP is never returned — only the HMAC. IP-fallback result is memoized
	 * for the current request to avoid redundant HMAC computation.
	 *
	 * Weakness is by design: cookies are clearable, IPs are shared/spoofable.
	 * The gateway uses this only as a rate-limit key, not a reliable identity.
	 *
	 * @since 1.5.0
	 *
	 * @return string|WP_Error 32-char hex identifier, or WP_Error if neither cookie nor fallback is available.
	 */
	public static function get_anonymous_user_id() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.

		if ( isset( $_COOKIE[ self::ANON_COOKIE_NAME ] ) ) {
			$cookie_value = sanitize_text_field( wp_unslash( $_COOKIE[ self::ANON_COOKIE_NAME ] ) );

			if ( self::is_valid_anon_id( $cookie_value ) ) {
				return $cookie_value;
			}
		}

		if ( ! headers_sent() ) {
			$minted = self::mint_anonymous_cookie();

			if ( ! is_wp_error( $minted ) ) {
				return $minted;
			}
		}

		if ( null !== self::$anon_id_cache ) {
			return self::$anon_id_cache;
		}

		$ip = self::get_client_ip();

		if ( '' === $ip ) {
			return new WP_Error(
				'no_visitor_identity',
				__( 'Cannot determine visitor identity: no cookie and no client IP.', 'wpe-auth-core' )
			);
		}

		$result = self::derive_user_id( $ip );

		if ( ! is_wp_error( $result ) ) {
			self::$anon_id_cache = $result;
		}

		return $result;
	}

	/**
	 * Mint a new anonymous cookie and return the generated ID.
	 *
	 * Extracted so the cookie-creation path can be tested via reflection.
	 *
	 * @since 1.5.0
	 *
	 * @return string|WP_Error 32-char hex identifier, or WP_Error on failure.
	 */
	protected static function mint_anonymous_cookie() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error union.
		try {
			$id = bin2hex( random_bytes( (int) ( self::ANON_ID_LENGTH / 2 ) ) );
		} catch ( \Exception $e ) {
			return new WP_Error(
				'entropy_exhausted',
				__( 'Could not generate anonymous visitor ID: insufficient entropy.', 'wpe-auth-core' )
			);
		}

		$domain = defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : '';

		/**
		 * Filters the anonymous visitor cookie lifetime.
		 *
		 * @since 1.5.0
		 *
		 * @param int $expiry Cookie lifetime in seconds. Default ANON_COOKIE_EXPIRY_SECONDS.
		 */
		$expiry = max( 1, (int) apply_filters( 'wpe_auth_anon_cookie_expiry', self::ANON_COOKIE_EXPIRY_SECONDS ) );

		$sent = setcookie(
			self::ANON_COOKIE_NAME,
			$id,
			array(
				'expires'  => time() + $expiry,
				'path'     => '/',
				'domain'   => $domain,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		if ( ! $sent ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for cookie delivery failure.
				error_log( 'wpe-auth-core: setcookie() returned false for ' . self::ANON_COOKIE_NAME . '; browser will not receive the cookie.' );
			}

			return new WP_Error(
				'cookie_send_failed',
				__( 'Could not send anonymous visitor cookie.', 'wpe-auth-core' )
			);
		}

		$_COOKIE[ self::ANON_COOKIE_NAME ] = $id;

		return $id;
	}

	/**
	 * Returns the client IP from the server environment.
	 *
	 * Uses REMOTE_ADDR only — X-Forwarded-For is untrusted and spoofable.
	 * WordPress behind a reverse proxy should configure REMOTE_ADDR
	 * correctly in wp-config.php.
	 *
	 * @return string Sanitized IP address, or empty string if unavailable.
	 */
	private static function get_client_ip(): string {
		if ( ! isset( $_SERVER['REMOTE_ADDR'] ) ) {
			return '';
		}

		$ip = trim( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) );

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Validates that a value is a well-formed anonymous visitor ID (32 lowercase hex chars).
	 *
	 * @param mixed $value Value to validate.
	 *
	 * @return bool True if valid.
	 */
	private static function is_valid_anon_id( $value ): bool {
		return is_string( $value ) && self::ANON_ID_LENGTH === strlen( $value ) && 1 === preg_match( '/^[0-9a-f]+$/', $value );
	}

	/**
	 * Singleton instance.
	 *
	 * @var Core|null
	 */
	private static $instance = null;

	/**
	 * Crypto component for keypair generation and JWT signing.
	 *
	 * @var Crypto
	 */
	private $crypto;

	/**
	 * Discovery client for oauth-ext authorization server metadata.
	 *
	 * @var Discovery
	 */
	private $discovery;

	/**
	 * HTTP client for auth service API calls.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Token management and caching component.
	 *
	 * @var Token
	 */
	private $token;

	/**
	 * Registration flow handler.
	 *
	 * @var Register
	 */
	private $register;

	/**
	 * Pending-connect transient wrapper.
	 *
	 * @var PendingConnect
	 */
	private $pending_connect;

	/**
	 * Project picker component.
	 *
	 * @var ProjectPicker
	 */
	private $project_picker;

	/**
	 * Gateway JWKS fetch/cache.
	 *
	 * @var GatewayJwks
	 */
	private $gateway_jwks;

	/**
	 * Gateway-signed-JWT verification primitives.
	 *
	 * @var GatewayVerify
	 */
	private $gateway_verify;

	/**
	 * Single-use jti tracking for gateway run tokens.
	 *
	 * @var JtiStore
	 */
	private $jti_store;

	/**
	 * REST authentication provider for gateway run tokens.
	 *
	 * @var GatewayVerifier
	 */
	private $gateway_verifier;

	/**
	 * "Connect WordPress Account" consent-flow handler.
	 *
	 * @var Consent
	 */
	private $consent;

	/**
	 * Audit log writer for consent and ability-execution events.
	 *
	 * @var AuditLog
	 */
	private $audit_log;

	/**
	 * Outbound site heartbeat and ability synchronization.
	 *
	 * @var Heartbeat
	 */
	private $heartbeat;

	/**
	 * Returns the singleton instance.
	 *
	 * @return Core
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor. Initializes sub-components and registers hooks.
	 *
	 * Private to enforce the singleton pattern.
	 */
	private function __construct() {
		$this->crypto          = new Crypto();
		$this->discovery       = new Discovery( self::oauth_ext_base_url() );
		$this->client          = new Client( self::catalog_url() );
		$this->register        = new Register( $this->crypto, $this->client, $this->discovery );
		$this->token           = new Token( $this->crypto, $this->client, $this->discovery );
		$this->heartbeat       = new Heartbeat( $this->client, $this->token );
		$this->pending_connect = new PendingConnect();
		$this->project_picker  = new ProjectPicker();
		$this->project_picker->init_hooks();

		// "Connect WordPress Account" remote ability execution.
		$this->gateway_jwks   = new GatewayJwks( $this->client );
		$this->gateway_verify = new GatewayVerify();
		$this->jti_store      = new JtiStore();

		$this->gateway_verifier = new GatewayVerifier(
			new RestRouteMatcher(),
			$this->gateway_jwks,
			$this->gateway_verify,
			$this->jti_store
		);

		$this->consent   = new Consent( $this, $this->gateway_jwks, $this->gateway_verify );
		$this->audit_log = new AuditLog();

		$this->init_hooks();
	}

	/**
	 * Resolve the active oauth-ext authorization server URL.
	 *
	 * `wpe_auth_oauth_ext_base_url` option wins when set (used by the
	 * compose seed for hybrid local-dev stacks). Otherwise the URL is
	 * read from the active environment in the env map.
	 *
	 * @return string
	 */
	public static function oauth_ext_base_url() {
		$override = (string) get_option( 'wpe_auth_oauth_ext_base_url', '' );

		if ( '' !== $override ) {
			$validated = UrlValidator::validate( $override, 'oauth-ext' );

			if ( ! is_wp_error( $validated ) ) {
				return $override;
			}

			self::log_url_validation_failure( 'wpe_auth_oauth_ext_base_url', $validated );
		}

		$env = self::environments()[ self::active_environment() ];

		return $env['oauth_ext_base_url'];
	}

	/**
	 * Resolve the active registration site catalog URL.
	 *
	 * `wpe_auth_service_url` option wins when set (the docker compose
	 * seed points it at http://registration-service:8080 so requests
	 * stay inside the compose network). Otherwise the URL is read
	 * from the active environment in the env map. This is the base
	 * URL the WP plugin POSTs `/sites` against.
	 *
	 * @return string
	 */
	public static function catalog_url() {
		$override = (string) get_option( 'wpe_auth_service_url', '' );

		if ( '' !== $override ) {
			$validated = UrlValidator::validate( $override, 'catalog' );

			if ( ! is_wp_error( $validated ) ) {
				return $override;
			}

			self::log_url_validation_failure( 'wpe_auth_service_url', $validated );
		}

		$env = self::environments()[ self::active_environment() ];

		return $env['catalog_url'];
	}

	/**
	 * Resolve the active AI gateway URL.
	 *
	 * `wpe_ai_gateway_url` option wins when set (used by the compose
	 * seed to route to the local docker hostname). Otherwise the URL
	 * is read from the active environment in the env map.
	 *
	 * @return string
	 */
	public static function gateway_url() {
		$override = (string) get_option( 'wpe_ai_gateway_url', '' );

		if ( '' !== $override ) {
			$validated = UrlValidator::validate( $override, 'gateway' );

			if ( ! is_wp_error( $validated ) ) {
				return $override;
			}

			self::log_url_validation_failure( 'wpe_ai_gateway_url', $validated );
		}

		$env = self::environments()[ self::active_environment() ];

		return $env['gateway_url'];
	}

	/**
	 * Resolve the active user-facing console URL.
	 *
	 * `wpe_auth_console_url` option wins when set (used by the compose
	 * seed to point at a locally-running Vite dev server). Otherwise
	 * the URL is read from the active environment in the env map.
	 * This is the base URL plugin admin screens link out to (e.g. the
	 * services grid card link, the connect-success redirect).
	 *
	 * @return string
	 */
	public static function console_url() {
		$override = (string) get_option( 'wpe_auth_console_url', '' );

		if ( '' !== $override ) {
			$validated = UrlValidator::validate( $override, 'console' );

			if ( ! is_wp_error( $validated ) ) {
				return $override;
			}

			self::log_url_validation_failure( 'wpe_auth_console_url', $validated );
		}

		$env = self::environments()[ self::active_environment() ];

		return $env['console_url'];
	}

	/**
	 * Log a URL validation failure.
	 *
	 * @param string   $option_name The wp_options key that failed validation.
	 * @param WP_Error $error       The validation error.
	 *
	 * @return void
	 */
	private static function log_url_validation_failure( string $option_name, WP_Error $error ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant validation failures.
			error_log(
				sprintf(
					'[wpe-auth-core] URL validation failed for %s: %s (code: %s)',
					$option_name,
					$error->get_error_message(),
					$error->get_error_code()
				)
			);
		}
	}

	/**
	 * Register all core hooks.
	 *
	 * @return void
	 */
	private function init_hooks() {
		$this->register->init_hooks();
		Connect::instance()->init_hooks();
		$this->gateway_verifier->init_hooks();
		$this->consent->init_hooks();
		$this->audit_log->init_hooks();
		$this->heartbeat->init_hooks();

		$this->maybe_migrate_keypair_format();
		$this->maybe_migrate_private_key();
		$this->maybe_migrate_hmac_secret();
		$this->maybe_drop_deprecated_options();
		$this->maybe_fix_autoload_options();
	}

	/**
	 * Ensure security-sensitive options are not autoloaded.
	 *
	 * Flips the autoload column to 'off' via direct $wpdb->update() — update_option()
	 * skips the DB write when the value is unchanged, leaving the autoload column
	 * untouched. Runs at most once per process via a static guard, then skipped on
	 * subsequent requests via the autoloaded wpe_auth_autoload_migrated flag.
	 *
	 * @return void
	 */
	private function maybe_fix_autoload_options() {
		static $ran = false;

		if ( $ran || '1' === get_option( 'wpe_auth_autoload_migrated', '' ) ) {
			return;
		}

		$ran = true;

		global $wpdb;

		$sensitive = array(
			'wpe_auth_private_key',
			'wpe_auth_client_id',
			'wpe_auth_key_id',
			'wpe_auth_account_id',
			'wpe_auth_site_hmac_secret',
		);

		$all_ok = true;
		foreach ( $sensitive as $option_name ) {
			if ( ! $this->disable_option_autoload( $wpdb, $option_name ) ) {
				$all_ok = false;
			}
		}

		if ( $all_ok ) {
			// Store with autoload=true so the guard check is an in-memory alloptions
			// hit rather than a fresh DB SELECT on every subsequent request.
			update_option( 'wpe_auth_autoload_migrated', '1', true );
		}
	}

	/**
	 * Flip the autoload column to 'off' for one option row.
	 *
	 * Returns true when the option is already non-autoloaded or the UPDATE succeeded;
	 * false on UPDATE failure so the caller can skip writing the migration flag.
	 *
	 * @param \wpdb  $wpdb        WordPress database instance.
	 * @param string $option_name Option to check.
	 * @return bool
	 */
	private function disable_option_autoload( $wpdb, string $option_name ): bool {
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				$option_name
			)
		);

		// All values treated as autoloaded across WP versions:
		// pre-6.6: 'yes'; 6.6+: 'on', 'auto-on', 'auto'.
		$autoloaded = array( 'yes', 'on', 'auto-on', 'auto' );
		if ( null === $row || ! in_array( $row->autoload, $autoloaded, true ) ) {
			return true;
		}

		$updated = $wpdb->update(
			$wpdb->options,
			array( 'autoload' => 'off' ),
			array( 'option_name' => $option_name )
		);

		if ( false === $updated ) {
			return false;
		}

		wp_cache_delete( $option_name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );

		return true;
	}

	/**
	 * Remove options that are now hardcoded as class constants or superseded.
	 *
	 * `wpe_auth_oauth_ext_resource` and `wpe_auth_oauth_ext_scope` no
	 * longer drive runtime behavior. `wpe_auth_token_expires_at` was replaced
	 * by the expires_at field inside the token transient envelope. Stale rows
	 * are harmless but get deleted here so wp_options stays clean on upgrade.
	 *
	 * @return void
	 */
	private function maybe_drop_deprecated_options() {
		foreach ( array( 'wpe_auth_oauth_ext_resource', 'wpe_auth_oauth_ext_scope', 'wpe_auth_token_expires_at' ) as $deprecated ) {
			if ( false !== get_option( $deprecated, false ) ) {
				delete_option( $deprecated );
			}
		}
	}

	/**
	 * Drop a stale keypair when the storage format has changed.
	 *
	 * Earlier installs stored an RSA PEM in `wpe_auth_private_key`. The
	 * current code expects a raw Ed25519 sodium secret key. When the
	 * recorded format version is anything other than the current one, we
	 * clear the credentials so the next admin connect re-registers with
	 * the new algorithm.
	 *
	 * @return void
	 */
	private function maybe_migrate_keypair_format() {
		if ( self::KEYPAIR_PLAINTEXT_VERSION === (string) get_option( 'wpe_auth_keypair_format_version', '' ) ) {
			return;
		}

		if ( ! empty( get_option( 'wpe_auth_private_key', '' ) ) ) {
			self::clear_registration();
		}

		update_option( 'wpe_auth_keypair_format_version', self::KEYPAIR_PLAINTEXT_VERSION, false );
	}

	/**
	 * Encrypt a plaintext private key that pre-dates encrypted storage.
	 *
	 * Only acts on values with no encryption prefix. GCM v2 values are left
	 * unchanged. Legacy CBC v1 values cannot be decrypted, so credentials are
	 * cleared to force re-registration with fresh GCM-encrypted material.
	 * On encryption failure the credentials are also cleared so the site
	 * re-registers once AUTH_KEY is available.
	 *
	 * @return void
	 */
	private function maybe_migrate_private_key() {
		$stored = get_option( 'wpe_auth_private_key', '' );

		if ( empty( $stored ) ) {
			return;
		}

		if ( 0 === strpos( $stored, Crypto::ENCRYPTED_PREFIX_V2 ) ) {
			return;
		}

		// Legacy CBC v1: no decrypt path exists; clear credentials so the site
		// re-registers with fresh GCM-encrypted material on the next admin connect.
		if ( 0 === strpos( $stored, Crypto::ENCRYPTED_PREFIX ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Legacy CBC-encrypted private key found; clearing credentials to force re-registration with GCM encryption.' );
			self::clear_registration();
			return;
		}

		$encrypted = Crypto::encrypt_private_key( $stored );

		if ( is_wp_error( $encrypted ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Could not encrypt plaintext private key during migration: ' . $encrypted->get_error_message() . '. Clearing credentials to force re-registration.' );
			self::clear_registration();
		} else {
			update_option( 'wpe_auth_private_key', $encrypted, false );
		}
	}

	/**
	 * Encrypt a plaintext site_hmac_secret that pre-dates encrypted storage.
	 *
	 * Only acts on values with no HMAC-secret-encryption prefix. A stored value
	 * of the wrong length or non-hex content is corrupt and is cleared to force
	 * re-registration rather than risk migrating garbage. On encryption
	 * failure the option is left as-is; derive_user_id() already treats an
	 * unencrypted value as absent, so callers still fail safe.
	 *
	 * @return void
	 */
	private function maybe_migrate_hmac_secret() {
		$stored = get_option( 'wpe_auth_site_hmac_secret', '' );

		if ( ! is_string( $stored ) || '' === $stored || 0 === strpos( $stored, Crypto::ENCRYPTED_HMAC_SECRET_PREFIX ) ) {
			return;
		}

		if ( self::HMAC_SECRET_HEX_LENGTH !== strlen( $stored ) || ! ctype_xdigit( $stored ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Corrupt wpe_auth_site_hmac_secret found during migration; clearing to force re-registration.' );
			delete_option( 'wpe_auth_site_hmac_secret' );
			return;
		}

		$encrypted = Crypto::encrypt_hmac_secret( strtolower( $stored ) );

		if ( is_wp_error( $encrypted ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Could not encrypt plaintext site_hmac_secret during migration: ' . $encrypted->get_error_message() );
			return;
		}

		update_option( 'wpe_auth_site_hmac_secret', $encrypted, false );
	}

	/**
	 * Activation routine — idempotent keypair generation.
	 *
	 * Each plugin calls this from its own activation hook.
	 * Only generates a keypair if one does not already exist.
	 *
	 * @return void
	 */
	public static function activate() {
		// Idempotent — dbDelta() no-ops when the table already
		// matches SCHEMA_VERSION. Runs regardless of keypair state, since
		// jti tracking is independent of the site-level "Connect" flow.
		( new JtiStore() )->activate();
		( new AuditLog() )->activate();

		if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
			return;
		}

		$existing_private_key = get_option( 'wpe_auth_private_key' );

		if ( ! empty( $existing_private_key ) ) {
			return;
		}

		$crypto  = new Crypto();
		$keypair = $crypto->generate_keypair();

		if ( is_wp_error( $keypair ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for activation failures.
			error_log( 'wpe-auth-core: Keypair generation failed during plugin activation: ' . $keypair->get_error_message() );
			return;
		}

		$encrypted = Crypto::encrypt_private_key( $keypair['private_key'] );

		if ( is_wp_error( $encrypted ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for activation failures.
			error_log( 'wpe-auth-core: Could not encrypt keypair during plugin activation: ' . $encrypted->get_error_message() );
			return;
		}

		update_option( 'wpe_auth_private_key', $encrypted, false );
		update_option( 'wpe_auth_public_key', $keypair['public_key'], false );
		update_option( 'wpe_auth_algorithm', $keypair['algorithm'], false );
		update_option( 'wpe_auth_keypair_format_version', self::KEYPAIR_PLAINTEXT_VERSION, false );
		update_option( 'wpe_auth_registered', false, false );
	}

	/**
	 * Revoke the site's oauth-ext client and notify the registration catalog.
	 *
	 * Call before clear_registration() so credentials are still readable, and
	 * only clear them once this returns true — a caller that clears regardless
	 * strands the registration: the gateway still shows the site as active
	 * while the site has thrown away the only credentials that could ever
	 * deregister it.
	 *
	 * Step 1 (pre-flight): read the RAT and RCU from options before minting a
	 *         token. get_token() → enforce_valid_registration() may call
	 *         clear_registration() on a site-copy (wpe_auth_site_copied), which
	 *         would wipe the RAT/RCU before Step 2 can use them.
	 * Step 2 (pre-flight): obtain an access token via get_token(). On a
	 *         site-copy path get_token() returns an error, so Step 3 is skipped
	 *         — but Step 4 can still run using the RAT from Step 1.
	 * Step 3: DELETE /v1/sites/{client_id} with the token from Step 2 — flips
	 *         the catalog row to revoked. This runs *before* Step 4 because
	 *         archiving the client prevents any further token minting, so a
	 *         failure here must leave the site able to retry.
	 * Step 4: DELETE {registration_client_uri} with the RAT from Step 1 —
	 *         archives the oauth-ext client. Best-effort: the catalog row is
	 *         already revoked, so a failure here is logged, not returned.
	 *
	 * @since 1.8.0 Returns true|WP_Error instead of void, and deregisters the
	 *               catalog row before archiving the oauth-ext client.
	 *
	 * @param string $client_id The oauth-ext client_id to deregister.
	 *
	 * @return true|WP_Error True once the catalog row is revoked — or once it is
	 *                       established that this site can never reach it —
	 *                       WP_Error when the failure is worth retrying.
	 */
	public static function deregister_catalog( string $client_id ) {
		if ( '' === $client_id ) {
			return new WP_Error(
				'deregister_missing_client_id',
				__( 'No site registration to deregister.', 'wpe-auth-core' )
			);
		}

		$instance = self::instance();

		// Step 1: snapshot RAT and RCU from options before get_token() runs.
		// enforce_valid_registration() inside get_token() may wipe these on a site-copy.
		$rat_encrypted           = (string) get_option( 'wpe_auth_registration_access_token', '' );
		$registration_client_uri = (string) get_option( 'wpe_auth_registration_client_uri', '' );

		// Step 2: obtain a valid access token. get_token() returns a cached
		// token when available and mints a fresh one when the cache is empty or
		// expired.
		$token = $instance->token()->get_token();

		if ( is_wp_error( $token ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: could not obtain token for catalog deregister: ' . $token->get_error_code() );

			if ( ! self::is_terminal_token_error( $token ) ) {
				// A transient failure — an oauth-ext blip, a timeout, a garbled
				// token response. The credential is still good, so leave it
				// alone: archiving it here would destroy the only thing a retry
				// could use and strand the registration permanently.
				return $token;
			}

			// The credential is provably unusable (already wiped by site-copy
			// detection, or never present), so no retry can ever reach the
			// catalog row. Archive the client best-effort and let the caller
			// finish the local half of the disconnect — refusing would leave
			// the site stuck "connected" with credentials that cannot work.
			self::revoke_oauth_ext_client_if_credentials_present( $instance, $rat_encrypted, $registration_client_uri );

			return true;
		}

		// Step 3: flip the catalog row while the client can still mint tokens.
		$catalog_result = self::deregister_catalog_row( $instance, $token, $client_id );

		if ( is_wp_error( $catalog_result ) ) {
			return $catalog_result;
		}

		// Step 4: archive the oauth-ext client.
		self::revoke_oauth_ext_client_if_credentials_present( $instance, $rat_encrypted, $registration_client_uri );

		return true;
	}

	/**
	 * Whether a get_token() failure means no retry could ever succeed.
	 *
	 * Terminal failures are those where no later attempt from this site could
	 * ever mint a usable token, in one of three ways:
	 *
	 * - The local credentials are already gone or were never there, because
	 *   site-copy detection wiped them or the site is not registered.
	 *   `wpe_auth_site_copied`, `wpe_auth_not_registered`,
	 *   `wpe_auth_missing_credentials`.
	 * - The environment cannot produce a client assertion at all, so signing
	 *   fails identically every time. `sodium_unavailable`,
	 *   `jwt_signing_failed`.
	 * - oauth-ext rejected the credential itself rather than failing to serve
	 *   the request. `auth_service_error` covers every non-2xx, so it is split
	 *   by status: a 4xx other than the throttling and timeout codes means the
	 *   client is unknown, archived, or not permitted, and retrying replays the
	 *   identical rejection. `wpe_auth_token_missing_site_scope` is the same
	 *   verdict reached from a 200 whose grant no longer carries the scope.
	 *
	 * Everything else — transport errors, 5xx, 408, 429, malformed responses —
	 * is transient: the credential is intact and a later attempt can still
	 * reach the catalog.
	 *
	 * The distinction matters in both directions, and both are traps. Treating
	 * a transient failure as terminal archives the only credential a retry
	 * could use, so a few seconds of downstream downtime permanently strands
	 * the registration. Treating a terminal failure as transient leaves the
	 * user clicking a disconnect button that is guaranteed to keep failing,
	 * with no way to finish. Default to transient when unsure: a stuck retry is
	 * recoverable once the classification is corrected, a destroyed credential
	 * is not.
	 *
	 * @since 1.8.0
	 *
	 * @param WP_Error $error Error returned by get_token().
	 *
	 * @return bool True when the failure is unrecoverable.
	 */
	private static function is_terminal_token_error( WP_Error $error ): bool {
		$code = $error->get_error_code();

		if ( 'auth_service_error' === $code ) {
			return self::is_terminal_auth_status( $error );
		}

		return in_array(
			$code,
			array(
				'wpe_auth_site_copied',
				'wpe_auth_not_registered',
				'wpe_auth_missing_credentials',
				'wpe_auth_token_missing_site_scope',
				'sodium_unavailable',
				'jwt_signing_failed',
			),
			true
		);
	}

	/**
	 * Whether an oauth-ext non-2xx response rejected the credential for good.
	 *
	 * Client::error_from_response() always attaches the status code, but treat
	 * a missing or unrecognised one as transient so an unexpected error shape
	 * can never be the thing that destroys a working credential.
	 *
	 * @since 1.8.0
	 *
	 * @param WP_Error $error Error carrying an `auth_service_error` code.
	 *
	 * @return bool True when the status means a retry is pointless.
	 */
	private static function is_terminal_auth_status( WP_Error $error ): bool {
		$data = $error->get_error_data();

		if ( ! is_array( $data ) || ! isset( $data['status_code'] ) ) {
			return false;
		}

		$status = (int) $data['status_code'];

		// 408 and 429 are 4xx but explicitly mean "try again".
		if ( 408 === $status || 429 === $status ) {
			return false;
		}

		return $status >= 400 && $status < 500;
	}

	/**
	 * Revoke the oauth-ext client registration when RAT/URI credentials are stored.
	 *
	 * @param Core   $instance                Auth core instance.
	 * @param string $rat_encrypted           Encrypted registration access token.
	 * @param string $registration_client_uri RFC 7592 client management URI.
	 *
	 * @return void
	 */
	private static function revoke_oauth_ext_client_if_credentials_present(
		Core $instance,
		string $rat_encrypted,
		string $registration_client_uri
	): void {
		if ( '' === $rat_encrypted || '' === $registration_client_uri ) {
			return;
		}

		$rat = Crypto::decrypt_private_key( $rat_encrypted );

		if ( '' === $rat ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: could not decrypt registration_access_token for oauth-ext revoke' );
			return;
		}

		$revoke_result = $instance->client()->revoke_oauth_ext_client( $registration_client_uri, $rat );

		if ( ! is_wp_error( $revoke_result ) ) {
			return;
		}

		$revoke_data   = $revoke_result->get_error_data();
		$revoke_status = is_array( $revoke_data ) && isset( $revoke_data['status_code'] )
			? ' HTTP ' . (int) $revoke_data['status_code']
			: '';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
		error_log( 'wpe-auth-core: oauth-ext client revoke failed: ' . $revoke_result->get_error_code() . $revoke_status );
	}

	/**
	 * Notify the registration catalog to flip the row to revoked.
	 *
	 * @param Core   $instance  Auth core instance.
	 * @param string $token     Site access token.
	 * @param string $client_id OAuth client ID.
	 *
	 * @return true|WP_Error True on success, the underlying WP_Error on failure.
	 */
	private static function deregister_catalog_row( Core $instance, string $token, string $client_id ) {
		$catalog_result = $instance->client()->deregister_site_catalog( $token, $client_id );

		if ( is_wp_error( $catalog_result ) ) {
			$catalog_data   = $catalog_result->get_error_data();
			$catalog_status = is_array( $catalog_data ) && isset( $catalog_data['status_code'] )
				? ' HTTP ' . (int) $catalog_data['status_code']
				: '';
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: catalog deregister failed: ' . $catalog_result->get_error_code() . $catalog_status );

			return $catalog_result;
		}

		return true;
	}

	/**
	 * Clear all registration credentials, tokens, and related state.
	 *
	 * @return void
	 */
	public static function clear_registration() {
		$options = array(
			'wpe_auth_client_id',
			// The gateway keys site_id per account, and an account move issues a
			// new one. A disconnect may be followed by a reconnect under a
			// different account, so a retained site_id would address another
			// tenant's row — the gateway answers 404, and the site_id-first
			// lookups never fall back while a value is present. Registration
			// re-persists it from the catalog response.
			'wpe_auth_site_id',
			'wpe_auth_key_id',
			'wpe_auth_private_key',
			'wpe_auth_public_key',
			'wpe_auth_algorithm',
			'wpe_auth_registered',
			'wpe_auth_registered_site_url',
			'wpe_auth_registration_access_token',
			'wpe_auth_registration_client_uri',
			'wpe_auth_account_id',
			'wpe_auth_known_scopes',
			// Per-client: a new registration is granted the current scope, so a
			// pin left over from the previous client must not survive.
			Token::CLIENT_SCOPE_OPTION,
			'wpe_auth_token_expires_at',
			'wpe_auth_project_id',
			'wpe_auth_project_name',
			'wpe_auth_site_hmac_secret',
			Heartbeat::OPTION_LAST_ATTEMPT,
			Heartbeat::OPTION_LAST_SUCCESS,
			Heartbeat::OPTION_LOCK,
			Heartbeat::OPTION_DIRTY,
			Heartbeat::OPTION_HASH,
			Heartbeat::OPTION_LAST_SYNC,
			Heartbeat::OPTION_REVOCATION_REASON,
		);

		foreach ( $options as $option ) {
			delete_option( $option );
		}

		delete_transient( Token::TRANSIENT_KEY );

		self::clear_level2_local_cache();

		self::$anon_id_cache = null;

		$crypto  = new Crypto();
		$keypair = $crypto->generate_keypair();

		if ( is_wp_error( $keypair ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
			error_log( 'wpe-auth-core: Failed to generate replacement keypair after clearing registration: ' . $keypair->get_error_message() );
		} else {
			$encrypted = Crypto::encrypt_private_key( $keypair['private_key'] );

			if ( is_wp_error( $encrypted ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
				error_log( 'wpe-auth-core: Could not encrypt newly generated private key after clearing registration: ' . $encrypted->get_error_message() . '. Re-registration will be required once encryption is available.' );
			} else {
				update_option( 'wpe_auth_private_key', $encrypted, false );
				update_option( 'wpe_auth_public_key', $keypair['public_key'], false );
				update_option( 'wpe_auth_algorithm', $keypair['algorithm'], false );
				update_option( 'wpe_auth_keypair_format_version', self::KEYPAIR_PLAINTEXT_VERSION, false );
			}
		}
	}

	/**
	 * Clear per-user Level 2 ("Connect WordPress Account") UI cache.
	 *
	 * The ai-gateway wp_user_connections table is authoritative for remote
	 * grants; this meta only drives wp-admin labels. Cleared whenever Level 1
	 * credentials are wiped so users must re-complete Level 2 after reconnect.
	 *
	 * @return void
	 */
	public static function clear_level2_local_cache(): void {
		delete_metadata( 'user', 0, Consent::WP_ACCOUNT_CONNECTED_META_KEY, '', true );
	}

	/**
	 * Check whether any other plugin sharing the vendor-lib is active.
	 *
	 * Used by uninstall handlers to avoid clearing shared auth data
	 * while a sibling plugin still needs it.
	 *
	 * @param string $caller Plugin basename of the caller (e.g. 'wpe-auth/wpe-auth.php').
	 * @return bool True if at least one sibling is active.
	 */
	public static function has_active_sibling( string $caller ): bool {
		/**
		 * Filters the list of plugins that share wpe-auth-core.
		 *
		 * Each plugin registers itself via this filter in its main file
		 * so the family list stays dynamic — no hardcoded roster in the
		 * vendor-lib that must be updated for every new plugin.
		 *
		 * @param array<int, string> $family Plugin basenames (e.g. 'wpe-auth/wpe-auth.php').
		 */
		$family = (array) apply_filters( 'wpe_auth_core_family_plugins', array() );
		$active = (array) get_option( 'active_plugins', array() );

		// Network-activated plugins live in active_sitewide_plugins (a site
		// option keyed by plugin basename), not the per-site active_plugins
		// list. Without this branch, uninstalling a per-site sibling on
		// multisite would wipe shared credentials still in use by a
		// network-active plugin.
		if ( is_multisite() ) {
			$sitewide = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active   = array_merge( $active, array_keys( $sitewide ) );
		}

		foreach ( $family as $plugin ) {
			if ( $plugin !== $caller && in_array( $plugin, $active, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Clear all plugin data including service configuration.
	 *
	 * @return void
	 */
	public static function clear_all() {
		self::clear_registration();

		self::flush_discovery_cache();

		// Drop the jti-tracking and audit-log tables. Safe even
		// though it's shared machinery — clear_all() itself is only called
		// when no sibling plugin is still active (PHP-60).
		( new JtiStore() )->uninstall();
		( new AuditLog() )->uninstall();

		$uninstall_options = array(
			'wpe_auth_private_key',
			'wpe_auth_public_key',
			'wpe_auth_algorithm',
			'wpe_auth_service_url',
			'wpe_auth_service_public_url',
			'wpe_auth_active_environment',
			'wpe_auth_oauth_ext_base_url',
			'wpe_auth_console_url',
			'wpe_ai_gateway_url',
			'wpe_auth_dismissed_scopes',
			'wpe_auth_keypair_format_version',
			'wpe_auth_auto_installed_plugins',
			'wpe_auth_install_failures',
			'wpe_auth_auto_install_enabled',
			'wpe_auth_pending_installs',
			'wpe_auth_autoload_migrated',
			'wpe_auth_lifecycle_buffer',
			'wpe_auth_copy_detected',
		);

		foreach ( $uninstall_options as $option ) {
			delete_option( $option );
		}

		LifecycleBuffer::clear_install_dedupes();

		// Bulk-delete per-user admin-notice transients (unbounded count — one per admin user).
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk-delete of per-user transients during uninstall; no WP API equivalent for wildcard transient deletion.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_wpe_auth_admin_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_wpe_auth_admin_' ) . '%'
			)
		);
	}

	/**
	 * Drop the cached oauth-ext discovery document.
	 *
	 * Call after changing the active oauth-ext base URL so the next
	 * discovery lookup hits the new authorization server.
	 *
	 * @return void
	 */
	public static function flush_discovery_cache() {
		$baseurl = self::oauth_ext_base_url();

		if ( '' === $baseurl ) {
			return;
		}

		delete_transient( Discovery::TRANSIENT_PREFIX . md5( rtrim( $baseurl, '/' ) ) );
	}

	/**
	 * Returns the Crypto sub-component.
	 *
	 * @return Crypto
	 */
	public function crypto() {
		return $this->crypto;
	}

	/**
	 * Returns the Discovery sub-component.
	 *
	 * @return Discovery
	 */
	public function discovery() {
		return $this->discovery;
	}

	/**
	 * Returns the HTTP Client sub-component.
	 *
	 * @return Client
	 */
	public function client() {
		return $this->client;
	}

	/**
	 * Returns the Token sub-component.
	 *
	 * @return Token
	 */
	public function token() {
		return $this->token;
	}

	/**
	 * Pending-connect transient wrapper accessor.
	 *
	 * @return PendingConnect
	 */
	public function pending_connect(): PendingConnect {
		return $this->pending_connect;
	}

	/**
	 * Project picker component accessor.
	 *
	 * @return ProjectPicker
	 */
	public function project_picker(): ProjectPicker {
		return $this->project_picker;
	}

	/**
	 * Returns the Register sub-component.
	 *
	 * @return Register
	 */
	public function register() {
		return $this->register;
	}

	/**
	 * Gateway JWKS fetch/cache accessor.
	 *
	 * @return GatewayJwks
	 */
	public function gateway_jwks(): GatewayJwks {
		return $this->gateway_jwks;
	}

	/**
	 * Single-use jti tracking accessor.
	 *
	 * @return JtiStore
	 */
	public function jti_store(): JtiStore {
		return $this->jti_store;
	}

	/**
	 * "Connect WordPress Account" consent-flow handler accessor.
	 *
	 * @return Consent
	 */
	public function consent(): Consent {
		return $this->consent;
	}

	/**
	 * Audit log writer accessor.
	 *
	 * @return AuditLog
	 */
	public function audit_log(): AuditLog {
		return $this->audit_log;
	}

	/**
	 * Outbound heartbeat accessor.
	 *
	 * @since 1.8.0
	 *
	 * @return Heartbeat
	 */
	public function heartbeat(): Heartbeat {
		return $this->heartbeat;
	}
}
