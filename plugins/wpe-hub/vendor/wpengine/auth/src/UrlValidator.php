<?php
/**
 * URL validation for WPE Auth Core.
 *
 * Provides SSRF protection by validating service URLs against an allowlist
 * of known WP Engine domains and enforcing HTTPS for production endpoints.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class UrlValidator
 *
 * Validates URLs to prevent Server-Side Request Forgery (SSRF) attacks.
 * All service URLs (oauth-ext, catalog, gateway, console) must pass
 * validation before being used for HTTP requests.
 */
class UrlValidator {

	/**
	 * Allowed domain suffixes for production/staging/development environments.
	 *
	 * @var array<string>
	 */
	const ALLOWED_DOMAIN_SUFFIXES = array(
		'.wpesvc.net',
		'.wpengine.com',
		'.wpenginedev.com',
	);

	/**
	 * Allowed exact hostnames for local development.
	 *
	 * These are only permitted when WP_DEBUG is true OR when
	 * WPE_AUTH_ALLOW_LOCAL_URLS is defined and true.
	 *
	 * @var array<string>
	 */
	const ALLOWED_LOCAL_HOSTNAMES = array(
		'localhost',
		'127.0.0.1',
		'[::1]', // parse_url() always returns IPv6 hosts wrapped in brackets.
		'registration-service',
		'ai-gateway',
		'oauth-ext',
	);

	/**
	 * Validate a service URL.
	 *
	 * Returns the URL unchanged if valid, or a WP_Error if validation fails.
	 * Validation checks:
	 * - URL is well-formed
	 * - Protocol is HTTPS (or HTTP only for allowed local development hosts)
	 * - Host matches allowed domain suffixes or local development hostnames
	 *
	 * @param string $url         The URL to validate.
	 * @param string $url_purpose Human-readable purpose for error messages (e.g., "oauth-ext", "catalog").
	 * @param bool   $require_ssl Whether to require HTTPS. Default true.
	 *
	 * @return string|WP_Error The validated URL on success, WP_Error on failure.
	 */
	public static function validate( string $url, string $url_purpose, bool $require_ssl = true ) {
		if ( '' === $url ) {
			return new WP_Error(
				'wpe_auth_url_empty',
				sprintf(
					/* translators: %s: purpose of the URL (e.g., "oauth-ext", "catalog") */
					__( 'The %s URL is not configured.', 'wpe-auth-core' ),
					$url_purpose
				)
			);
		}

		$parsed = wp_parse_url( $url );

		if ( false === $parsed || ! isset( $parsed['scheme'], $parsed['host'] ) ) {
			return new WP_Error(
				'wpe_auth_url_malformed',
				sprintf(
					/* translators: %s: purpose of the URL */
					__( 'The %s URL is malformed.', 'wpe-auth-core' ),
					$url_purpose
				)
			);
		}

		$scheme = strtolower( $parsed['scheme'] );
		$host   = strtolower( $parsed['host'] );

		// Only HTTP and HTTPS schemes are allowed - reject all others (gopher, file, dict, etc.)
		// to prevent SSRF attacks regardless of require_ssl setting.
		if ( 'https' !== $scheme && 'http' !== $scheme ) {
			return new WP_Error(
				'wpe_auth_url_invalid_scheme',
				sprintf(
					/* translators: %s: purpose of the URL */
					__( 'The %s URL must use HTTP or HTTPS.', 'wpe-auth-core' ),
					$url_purpose
				)
			);
		}

		$is_local_dev_allowed = self::is_local_development_allowed();
		$is_local_host        = self::is_local_hostname( $host );

		$is_http_allowed = 'http' === $scheme && $is_local_dev_allowed && $is_local_host;

		if ( 'https' !== $scheme && ! $is_http_allowed && $require_ssl ) {
			return new WP_Error(
				'wpe_auth_url_not_https',
				sprintf(
					/* translators: %s: purpose of the URL */
					__( 'The %s URL must use HTTPS.', 'wpe-auth-core' ),
					$url_purpose
				)
			);
		}

		if ( ! self::is_allowed_host( $host, $is_local_dev_allowed ) ) {
			return new WP_Error(
				'wpe_auth_url_untrusted_host',
				sprintf(
					/* translators: %s: purpose of the URL */
					__( 'The %s URL points to an untrusted host.', 'wpe-auth-core' ),
					$url_purpose
				)
			);
		}

		return $url;
	}

	/**
	 * Validate that an endpoint URL shares the same origin as a base URL.
	 *
	 * Used to verify that discovery document endpoints point back to the
	 * same authorization server, preventing discovery document poisoning.
	 *
	 * @param string $endpoint_url The endpoint URL to validate.
	 * @param string $base_url     The expected base URL (issuer).
	 * @param string $endpoint_name Human-readable endpoint name for errors.
	 *
	 * @return string|WP_Error The validated URL on success, WP_Error on failure.
	 */
	public static function validate_same_origin( string $endpoint_url, string $base_url, string $endpoint_name ) {
		$base_parsed     = wp_parse_url( $base_url );
		$endpoint_parsed = wp_parse_url( $endpoint_url );

		if ( false === $base_parsed || false === $endpoint_parsed ) {
			return new WP_Error(
				'wpe_auth_url_malformed',
				sprintf(
					/* translators: %s: endpoint name */
					__( 'The %s endpoint URL is malformed.', 'wpe-auth-core' ),
					$endpoint_name
				)
			);
		}

		$base_scheme     = isset( $base_parsed['scheme'] ) ? strtolower( $base_parsed['scheme'] ) : '';
		$endpoint_scheme = isset( $endpoint_parsed['scheme'] ) ? strtolower( $endpoint_parsed['scheme'] ) : '';

		$base_host     = isset( $base_parsed['host'] ) ? strtolower( $base_parsed['host'] ) : '';
		$endpoint_host = isset( $endpoint_parsed['host'] ) ? strtolower( $endpoint_parsed['host'] ) : '';

		// Defense-in-depth: reject if base_url lacks scheme or host. Today all callers
		// pass validated base URLs, but this guards against future misuse.
		if ( '' === $base_scheme || '' === $base_host ) {
			return new WP_Error(
				'wpe_auth_url_malformed',
				sprintf(
					/* translators: %s: endpoint name */
					__( 'The base URL for %s validation is malformed.', 'wpe-auth-core' ),
					$endpoint_name
				)
			);
		}

		$base_port     = isset( $base_parsed['port'] ) ? (int) $base_parsed['port'] : self::default_port( $base_scheme );
		$endpoint_port = isset( $endpoint_parsed['port'] ) ? (int) $endpoint_parsed['port'] : self::default_port( $endpoint_scheme );

		if ( $base_scheme !== $endpoint_scheme || $base_host !== $endpoint_host || $base_port !== $endpoint_port ) {
			return new WP_Error(
				'wpe_auth_url_origin_mismatch',
				sprintf(
					/* translators: %s: endpoint name */
					__( 'The %s endpoint does not match the expected origin.', 'wpe-auth-core' ),
					$endpoint_name
				)
			);
		}

		return $endpoint_url;
	}

	/**
	 * Check if local development URLs are allowed.
	 *
	 * SECURITY NOTE: Local development URLs (localhost, docker hostnames) are
	 * only allowed when WP_DEBUG is true or WPE_AUTH_ALLOW_LOCAL_URLS is set.
	 * If WP_DEBUG is accidentally left enabled in production (a common
	 * misconfiguration), an attacker with wp_options write access could
	 * potentially set service URLs to local hostnames. The risk is mitigated
	 * by the fact that these hostnames must still resolve and be reachable
	 * from the WordPress server.
	 *
	 * @return bool
	 */
	private static function is_local_development_allowed(): bool {
		if ( defined( 'WPE_AUTH_ALLOW_LOCAL_URLS' ) && WPE_AUTH_ALLOW_LOCAL_URLS ) {
			return true;
		}

		return defined( 'WP_DEBUG' ) && WP_DEBUG;
	}

	/**
	 * Check if a hostname is in the local development allowlist.
	 *
	 * @param string $host The hostname to check.
	 *
	 * @return bool
	 */
	private static function is_local_hostname( string $host ): bool {
		return in_array( $host, self::ALLOWED_LOCAL_HOSTNAMES, true );
	}

	/**
	 * Check if a hostname is allowed (production domains or local dev).
	 *
	 * @param string $host                   The hostname to check.
	 * @param bool   $is_local_dev_allowed   Whether local development hosts are permitted.
	 *
	 * @return bool
	 */
	private static function is_allowed_host( string $host, bool $is_local_dev_allowed ): bool {
		foreach ( self::ALLOWED_DOMAIN_SUFFIXES as $suffix ) {
			if ( self::str_ends_with( $host, $suffix ) ) {
				return true;
			}
		}

		if ( $is_local_dev_allowed && self::is_local_hostname( $host ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Get the default port for a URL scheme.
	 *
	 * @param string $scheme URL scheme.
	 *
	 * @return int
	 */
	private static function default_port( string $scheme ): int {
		return 'https' === $scheme ? 443 : 80;
	}

	/**
	 * Check if a string ends with a suffix.
	 *
	 * Polyfill for str_ends_with() which requires PHP 8.0+.
	 *
	 * @param string $haystack The string to search in.
	 * @param string $needle   The suffix to search for.
	 *
	 * @return bool
	 */
	private static function str_ends_with( string $haystack, string $needle ): bool {
		if ( '' === $needle ) {
			return true;
		}

		$length = strlen( $needle );

		return substr( $haystack, -$length ) === $needle;
	}
}
