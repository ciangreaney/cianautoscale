<?php
/**
 * WordPress REST authentication provider for ai-gateway-signed execution
 * tokens.
 *
 * Hooks determine_current_user / rest_authentication_errors — the same
 * sanctioned, general-purpose extension point WordPress core's own
 * Application Passwords feature uses, and the documented mechanism for
 * third-party REST authentication providers.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class GatewayVerifier
 */
class GatewayVerifier {

	/**
	 * Hook priority — matches WordPress core's Application Passwords
	 * provider, which this verifier follows the same multi-provider contract
	 * as.
	 *
	 * @var int
	 */
	const HOOK_PRIORITY = 20;

	/**
	 * HTTP header carrying the per-site HMAC binding.
	 *
	 * @var string
	 */
	const HMAC_HEADER = 'HTTP_X_WPE_ABILITY_HMAC';

	/**
	 * Required typ claim for an run token.
	 *
	 * @var string
	 */
	const TYP_ABILITY_RUN = 'wpe-ability-run';

	/**
	 * Route matcher.
	 *
	 * @var RestRouteMatcher
	 */
	private $route_matcher;

	/**
	 * JWKS fetch/cache.
	 *
	 * @var GatewayJwks
	 */
	private $jwks;

	/**
	 * Verification primitives.
	 *
	 * @var GatewayVerify
	 */
	private $verify;

	/**
	 * Single-use jti tracking.
	 *
	 * @var JtiStore
	 */
	private $jti_store;

	/**
	 * The rejection error for the current request, if any. Read by
	 * rest_authentication_errors() to surface a definite auth failure rather
	 * than silently falling through to an anonymous/cookie-authenticated
	 * request once a gateway credential was actually presented.
	 *
	 * @var WP_Error|null
	 */
	private $last_error = null;

	/**
	 * Compact JWT of the verification already performed this request, if any.
	 *
	 * @var string
	 */
	private $verified_jwt = '';

	/**
	 * HMAC header of the verification already performed this request, if any.
	 *
	 * @var string
	 */
	private $verified_hmac = '';

	/**
	 * Whether verify_and_resolve has already run for verified_jwt this request.
	 *
	 * @var bool
	 */
	private $has_verified = false;

	/**
	 * Resolved WP user id from the cached verification, or false on failure.
	 *
	 * @var int|false
	 */
	private $verified_user_id = false;

	/**
	 * Constructor.
	 *
	 * @param RestRouteMatcher $route_matcher Route matcher.
	 * @param GatewayJwks      $jwks          JWKS fetch/cache.
	 * @param GatewayVerify    $verify        Verification primitives.
	 * @param JtiStore         $jti_store     Single-use jti tracking.
	 */
	public function __construct(
		RestRouteMatcher $route_matcher,
		GatewayJwks $jwks,
		GatewayVerify $verify,
		JtiStore $jti_store
	) {
		$this->route_matcher = $route_matcher;
		$this->jwks          = $jwks;
		$this->verify        = $verify;
		$this->jti_store     = $jti_store;
	}

	/**
	 * Register the WordPress hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_filter( 'determine_current_user', array( $this, 'determine_current_user' ), self::HOOK_PRIORITY );
		add_filter( 'rest_authentication_errors', array( $this, 'rest_authentication_errors' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'maybe_decode_query_input' ), 10, 3 );
	}

	/**
	 * JSON-decode the `input` query parameter for GET/DELETE ability run
	 * requests, before the run controller reads it.
	 *
	 * WordPress core's run controller reads GET/DELETE input straight from the
	 * query string without JSON-decoding it (see
	 * WP_REST_Abilities_V1_Run_Controller::get_input_from_request()), so an
	 * object sent as `?input={"id":5}` reaches the ability as the raw string
	 * `{"id":5}` and fails the ability's `type: object` schema. ai-gateway must
	 * send read/delete arguments this way — a query string cannot otherwise
	 * carry a typed JSON object (PHP bracket-array syntax flattens every scalar
	 * to a string, so `per_page` would arrive as "5" and `force` as the truthy
	 * string "false"). This filter runs before the permission and execute
	 * callbacks (rest_request_before_callbacks precedes both) and rewrites the
	 * `input` param to the decoded, correctly-typed value.
	 *
	 * Scoped strictly to the abilities run route with GET/DELETE and a string
	 * `input` that parses as JSON, so it never alters any other request.
	 *
	 * @param mixed $response Response from a prior callback; returned unchanged.
	 * @param mixed ...$args  Remaining rest_request_before_callbacks arguments:
	 *                        the matched route handler (unused) followed by the
	 *                        current REST request. Read positionally so no
	 *                        unused $handler parameter is declared; the request
	 *                        is type-checked below (an untyped filter arg, not
	 *                        guaranteed to be a WP_REST_Request).
	 *
	 * @return mixed The unchanged $response.
	 */
	public function maybe_decode_query_input( $response, ...$args ) {
		$request = $args[1] ?? null;

		if ( is_wp_error( $response ) || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}

		$method = $request->get_method();
		if ( 'GET' !== $method && 'DELETE' !== $method ) {
			return $response;
		}

		// Only a gateway-credentialed request can be a remote ability run, so
		// skip the route-matching work for the far more common cookie/public
		// GET/DELETE REST traffic — mirroring determine_current_user's cheap
		// credential-presence short-circuit rather than matching every request.
		if ( '' === $this->extract_bearer_token() || '' === $this->extract_hmac_header() ) {
			return $response;
		}

		$route_match = $this->route_matcher->match();
		if ( null === $route_match || RestRouteMatcher::TYPE_RUN !== $route_match['type'] ) {
			return $response;
		}

		$query_params = $request->get_query_params();
		if ( ! isset( $query_params['input'] ) || ! is_string( $query_params['input'] ) ) {
			return $response;
		}

		$raw     = $query_params['input'];
		$decoded = null;
		if ( ! $this->try_decode_query_input_json( $raw, $decoded ) ) {
			// Leave a non-JSON value untouched for core to validate/reject.
			return $response;
		}

		$request->set_param( 'input', $decoded );

		return $response;
	}

	/**
	 * Decode a GET/DELETE `input` query value to typed JSON.
	 *
	 * Ai-gateway sends base64url-encoded JSON for query runs so hosting stacks
	 * cannot strip double-quote characters from the wire value. Literal JSON is
	 * still accepted for backwards compatibility during rollout.
	 *
	 * @param string $raw     Raw `input` query value.
	 * @param mixed  $decoded Decoded JSON value on success (may be null).
	 *
	 * @return bool True when $raw is valid JSON (literal or base64url-encoded).
	 */
	private function try_decode_query_input_json( string $raw, &$decoded ): bool {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return false;
		}

		$literal = json_decode( $raw, true );
		if ( JSON_ERROR_NONE === json_last_error() ) {
			$decoded = $literal;
			return true;
		}

		$decoded_b64 = $this->base64url_decode( $raw );
		if ( false === $decoded_b64 ) {
			return false;
		}

		$from_b64 = json_decode( $decoded_b64, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return false;
		}

		$decoded = $from_b64;
		return true;
	}

	/**
	 * Decode URL-safe base64 without padding (RFC 4648 section 5).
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

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Base64url decoding for ability input transport, not obfuscation.
		return base64_decode( $padded, true );
	}

	/**
	 * Callback for the determine_current_user filter.
	 *
	 * Returns $user unchanged for every request this provider does not
	 * apply to — no gateway credential present, or a route outside the
	 * two-route allow-list — per core's documented multi-provider contract.
	 * Once a gateway credential is present AND the route is allow-listed,
	 * this provider becomes the deciding authority for the request: it
	 * either resolves a real WP user id or fails definitively (never falls
	 * through to a different provider).
	 *
	 * @param int|false $user Current resolved user id, or false.
	 *
	 * @return int|false
	 */
	public function determine_current_user( $user ) {
		$jwt_compact   = $this->extract_bearer_token();
		$provided_hmac = $this->extract_hmac_header();

		if ( '' === $jwt_compact || '' === $provided_hmac ) {
			$this->last_error = null;

			return $user;
		}

		if ( $this->has_verified && $this->verified_jwt === $jwt_compact && $this->verified_hmac === $provided_hmac ) {
			return $this->verified_user_id;
		}

		$this->last_error = null;

		$route_match = $this->route_matcher->match();

		if ( null === $route_match ) {
			return $user;
		}

		$resolved = $this->verify_and_resolve( $jwt_compact, $provided_hmac, $route_match );

		if ( is_wp_error( $resolved ) ) {
			$this->remember_verification( $jwt_compact, $provided_hmac, false, $resolved );
			$this->log_attempt( false, $route_match, null, $resolved->get_error_code() );

			return false;
		}

		$this->remember_verification( $jwt_compact, $provided_hmac, $resolved, null );
		$this->log_attempt( true, $route_match, $resolved, '' );

		return $resolved;
	}

	/**
	 * Cache this request's verification so a second determine_current_user
	 * call does not consume the jti again.
	 *
	 * @param string        $jwt      Compact JWT that was verified.
	 * @param string        $hmac     HMAC header that was verified.
	 * @param int|false     $user_id  Resolved user id, or false on failure.
	 * @param WP_Error|null $error    Rejection to re-surface, if any.
	 *
	 * @return void
	 */
	private function remember_verification( string $jwt, string $hmac, $user_id, $error ) {
		$this->has_verified     = true;
		$this->verified_jwt     = $jwt;
		$this->verified_hmac    = $hmac;
		$this->verified_user_id = $user_id;
		$this->last_error       = $error;
	}

	/**
	 * Callback for the rest_authentication_errors filter — surfaces a stored
	 * rejection as a definite REST error rather than letting a failed
	 * gateway-credential attempt silently fall through to anonymous access.
	 *
	 * @param WP_Error|null|true $result Existing result from an earlier provider.
	 *
	 * @return WP_Error|null|true
	 */
	public function rest_authentication_errors( $result ) {
		if ( null !== $result ) {
			return $result;
		}

		return $this->last_error;
	}

	/**
	 * Run the full verification chain and resolve a WP user id.
	 *
	 * Order matters and each step short-circuits: HMAC (cheap, local,
	 * constant-time) runs before any network-bound JWKS fetch — this is a
	 * deliberate DoS control, closing a fetch/write-amplification vector on
	 * the determine_current_user hot path for a caller who sprays the
	 * allow-listed route without knowing the site's actual secret.
	 *
	 * @param string                            $jwt_compact    Compact JWT string.
	 * @param string                            $provided_hmac  X-WPE-Ability-HMAC header value.
	 * @param array{type: string, name: string} $route_match Route match result.
	 *
	 * @return int|WP_Error
	 */
	private function verify_and_resolve( string $jwt_compact, string $provided_hmac, array $route_match ) {
		$site_hmac_secret = Core::get_site_hmac_secret_hex();

		if ( '' === $site_hmac_secret ) {
			return new WP_Error(
				'wpe_auth_gateway_hmac_missing',
				__( 'Site HMAC secret is missing. Reconnect the site to WP Engine AI.', 'wpe-auth-core' )
			);
		}

		if ( ! $this->verify->verify_hmac( $jwt_compact, $site_hmac_secret, $provided_hmac ) ) {
			return new WP_Error( 'wpe_auth_gateway_hmac_invalid', __( 'Gateway HMAC binding is invalid.', 'wpe-auth-core' ) );
		}

		$parsed = $this->verify->parse( $jwt_compact );

		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$kid = isset( $parsed['header']['kid'] ) && is_string( $parsed['header']['kid'] ) ? $parsed['header']['kid'] : '';

		if ( '' === $kid ) {
			return new WP_Error( 'wpe_auth_gateway_kid_missing', __( 'Token header is missing kid.', 'wpe-auth-core' ) );
		}

		$account_id = (string) get_option( 'wpe_auth_account_id', '' );
		// This path is reached only after verify_hmac() succeeded above, so it is
		// safe to opt into the cache-bypassing re-fetch on an unknown kid: the
		// HMAC gate stops an unauthenticated caller from driving JWKS fetches.
		$jwk = $this->jwks->get_key( $account_id, $kid, true );

		if ( is_wp_error( $jwk ) ) {
			return $jwk;
		}

		$sig_result = $this->verify->verify_signature( $parsed['signing_input'], $parsed['signature'], $jwk );

		if ( is_wp_error( $sig_result ) ) {
			return $sig_result;
		}

		$claims    = $parsed['claims'];
		$client_id = (string) get_option( 'wpe_auth_client_id', '' );
		// Both the list and run routes carry typ=wpe-ability-run, so this typ check
		// is not what discriminates between them — it only rejects other token
		// purposes (e.g. a consent proof) replayed against execution. The exact
		// route/method/body scoping is enforced separately by the payload_hash
		// binding (see verify_payload_hash); if that assumption ever changes, the
		// typ passed here must become route-specific.
		$claim_result = $this->verify->validate_claims( $claims, self::TYP_ABILITY_RUN, $client_id );

		if ( is_wp_error( $claim_result ) ) {
			return $claim_result;
		}

		$payload_result = $this->verify_payload_hash( $claims, $route_match );

		if ( is_wp_error( $payload_result ) ) {
			return $payload_result;
		}

		$jti = isset( $claims['jti'] ) && is_string( $claims['jti'] ) ? $claims['jti'] : '';
		// validate_claims() requires integer exp/iat and caps their difference.
		// Retain from *now* until exp + leeway so a token first seen late in its
		// lifetime still cannot replay during the trailing accepted window.
		$ttl = max( 1, $claims['exp'] + GatewayVerify::CLOCK_SKEW_LEEWAY_SECONDS - time() );

		if ( '' === $jti ) {
			return new WP_Error( 'wpe_auth_gateway_jti_missing', __( 'Token is missing jti.', 'wpe-auth-core' ) );
		}

		if ( ! $this->jti_store->check_and_consume( $jti, $ttl ) ) {
			return new WP_Error( 'wpe_auth_gateway_jti_replayed', __( 'Token has already been used.', 'wpe-auth-core' ) );
		}

		return $this->resolve_user_from_act_claim( $claims );
	}

	/**
	 * Recompute and compare the payload_hash claim against the actual
	 * incoming request: method + matched route + ability name + exact logical
	 * payload bytes. POST uses the raw body. GET/DELETE ability runs use the
	 * decoded raw `input` query value because those methods are bodyless and
	 * WordPress passes that query value to the ability.
	 *
	 * @param array<string, mixed>              $claims Decoded JWT claims.
	 * @param array{type: string, name: string} $route_match  Route match result.
	 *
	 * @return true|WP_Error
	 */
	private function verify_payload_hash( array $claims, array $route_match ) {
		if ( ! isset( $claims['payload_hash'] ) || ! is_string( $claims['payload_hash'] ) ) {
			return new WP_Error( 'wpe_auth_gateway_payload_hash_missing', __( 'Token is missing payload_hash.', 'wpe-auth-core' ) );
		}

		$method = $this->route_matcher->resolve_method();

		if ( RestRouteMatcher::TYPE_RUN === $route_match['type'] ) {
			$route = '/wp-abilities/v1/abilities/' . $route_match['name'] . '/run';
		} else {
			$name_suffix = '' !== $route_match['name'] ? '/' . $route_match['name'] : '';
			$route       = '/wp-abilities/v1/abilities' . $name_suffix;
		}

		$payload = $this->payload_hash_input( $method, $route_match );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		$expected = $this->verify->compute_payload_hash( $method, $route, $route_match['name'], $payload );

		if ( ! hash_equals( $expected, $claims['payload_hash'] ) ) {
			$this->log_payload_hash_mismatch(
				$method,
				$route,
				$route_match['name'],
				strlen( $payload ),
				(string) $claims['payload_hash'],
				$expected
			);

			return new WP_Error( 'wpe_auth_gateway_payload_hash_mismatch', __( 'Token payload_hash does not match the actual request.', 'wpe-auth-core' ) );
		}

		return true;
	}

	/**
	 * Log payload_hash mismatch diagnostics server-side for correlation with
	 * ai-gateway mint-time logs. Only length and hashes are logged — never
	 * payload content, which may contain user-supplied or PII-bearing data.
	 *
	 * @param string $method       HTTP method.
	 * @param string $route        Matched REST route path.
	 * @param string $ability_name Ability name.
	 * @param int    $payload_len  Payload byte length bound by the verifier.
	 * @param string $token_hash   payload_hash claim from the JWT.
	 * @param string $expected     Locally recomputed payload_hash.
	 *
	 * @return void
	 */
	private function log_payload_hash_mismatch(
		string $method,
		string $route,
		string $ability_name,
		int $payload_len,
		string $token_hash,
		string $expected
	): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional server-side diagnostic logging for auth failures.
		error_log(
			sprintf(
				'wpe-auth-core: payload_hash mismatch method=%s route=%s ability=%s payload_len=%d token_hash=%s expected_hash=%s',
				$this->sanitize_log_field( $method ),
				$this->sanitize_log_field( $route ),
				$this->sanitize_log_field( $ability_name ),
				$payload_len,
				$this->sanitize_log_field( $token_hash ),
				$this->sanitize_log_field( $expected )
			)
		);
	}

	/**
	 * Neutralize untrusted values before writing them to server logs.
	 *
	 * @param string $value Raw field value.
	 *
	 * @return string Safe value for log output.
	 */
	private function sanitize_log_field( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		// Strip control characters (including CR/LF) to prevent log injection.
		return (string) preg_replace( '/[\x00-\x1F\x7F]/', '_', $value );
	}

	/**
	 * Return the exact payload bytes bound by payload_hash.
	 *
	 * @param string                            $method      Resolved HTTP method.
	 * @param array{type: string, name: string} $route_match Matched route details.
	 *
	 * @return string|WP_Error
	 */
	private function payload_hash_input( string $method, array $route_match ) {
		$is_query_run = RestRouteMatcher::TYPE_RUN === $route_match['type']
			&& ( 'GET' === $method || 'DELETE' === $method );

		if ( ! $is_query_run ) {
			return $this->raw_request_body();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only REST authentication input; the signed JWT/HMAC are the authorization controls.
		if ( ! isset( $_GET['input'] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Exact query bytes are required for cryptographic binding; type validation and wp_unslash preserve them.
		$input = $_GET['input'];
		if ( ! is_string( $input ) ) {
			return new WP_Error( 'wpe_auth_gateway_payload_input_invalid', __( 'Ability input query parameter must be a string.', 'wpe-auth-core' ) );
		}

		return wp_unslash( $input );
	}

	/**
	 * Resolve the WP user id from the token's `act` claim (RFC 8693 nested
	 * object form: {"sub": "<wp_user_id>"}), applying the wp_user_registered_at
	 * reuse guard: a bare numeric user id can be silently reassigned to a
	 * different person across backups/migrations/restores on arbitrary
	 * third-party hosting, so the token's recorded binding timestamp must
	 * match the live user's own registration date. A missing/empty claim is
	 * a hard failure, never a skipped check — otherwise the one control that
	 * detects id reassignment could be disabled just by omitting the claim.
	 *
	 * @param array<string, mixed> $claims Decoded JWT claims.
	 *
	 * @return int|WP_Error
	 */
	private function resolve_user_from_act_claim( array $claims ) {
		if ( ! isset( $claims['act']['sub'] ) || ! is_string( $claims['act']['sub'] ) || ! ctype_digit( $claims['act']['sub'] ) ) {
			return new WP_Error( 'wpe_auth_gateway_act_missing', __( 'Token is missing a valid act claim.', 'wpe-auth-core' ) );
		}

		if ( ! isset( $claims['wp_user_registered_at'] ) || ! is_int( $claims['wp_user_registered_at'] ) ) {
			return new WP_Error( 'wpe_auth_gateway_needs_reconnect', __( 'Token is missing wp_user_registered_at; reconnect required.', 'wpe-auth-core' ) );
		}

		$wp_user_id = (int) $claims['act']['sub'];
		$user       = get_userdata( $wp_user_id );

		if ( false === $user ) {
			return new WP_Error( 'wpe_auth_gateway_user_not_found', __( 'Bound WordPress user no longer exists.', 'wpe-auth-core' ) );
		}

		$live_registered = strtotime( $user->user_registered . ' UTC' );

		// Fail closed when the live registration date is unparseable or zero
		// (e.g. a '0000-00-00 00:00:00' user_registered seen on some imports,
		// migrations, or restores): strtotime() returns false, which casts to
		// (int) 0. A token whose wp_user_registered_at is also 0 would then satisfy a
		// 0 === 0 comparison and silently disable the reuse guard for exactly the
		// id-reassignment case it exists to catch — so treat an unusable live
		// date as a hard needs_reconnect, never a passed check.
		if ( false === $live_registered || $live_registered <= 0 ) {
			return new WP_Error( 'wpe_auth_gateway_needs_reconnect', __( 'WordPress user registration date is unavailable; reconnect required.', 'wpe-auth-core' ) );
		}

		if ( (int) $live_registered !== (int) $claims['wp_user_registered_at'] ) {
			return new WP_Error( 'wpe_auth_gateway_needs_reconnect', __( 'WordPress user id has been reassigned since this connection was made; reconnect required.', 'wpe-auth-core' ) );
		}

		return $wp_user_id;
	}

	/**
	 * Fire the audit-logging action hook for every attempt, success or
	 * failure — required for sign-off, not optional. Composes with whatever
	 * logging destination a given install already uses.
	 *
	 * @param bool                              $success   Whether the attempt succeeded.
	 * @param array{type: string, name: string} $route_match     Matched route.
	 * @param int|null                          $wp_user_id Resolved WP user id, if successful.
	 * @param string                            $reason    Failure reason code, empty on success.
	 *
	 * @return void
	 */
	private function log_attempt( bool $success, array $route_match, $wp_user_id, string $reason ) {
		/**
		 * Fires on every attempted use of a gateway-signed ability token.
		 *
		 * @param array{
		 *   success: bool,
		 *   route_type: string,
		 *   ability_name: string,
		 *   wp_user_id: int|null,
		 *   reason: string,
		 *   time: int,
		 * } $context Attempt details.
		 */
		do_action(
			'wpe_auth_gateway_ability_used',
			array(
				'success'      => $success,
				'route_type'   => $route_match['type'],
				'ability_name' => $route_match['name'],
				'wp_user_id'   => $wp_user_id,
				'reason'       => $reason,
				'time'         => time(),
			)
		);
	}

	/**
	 * Extract the Bearer token from the Authorization header, if any.
	 *
	 * @return string
	 */
	private function extract_bearer_token(): string {
		$header = $this->get_authorization_header();

		if ( '' === $header || 0 !== stripos( $header, 'Bearer ' ) ) {
			return '';
		}

		return trim( substr( $header, 7 ) );
	}

	/**
	 * Read the Authorization header from $_SERVER, accounting for the two
	 * common ways it's exposed (HTTP_AUTHORIZATION and, on some SAPIs
	 * running as CGI/FastCGI, REDIRECT_HTTP_AUTHORIZATION).
	 *
	 * @return string
	 */
	private function get_authorization_header(): string {
		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
		}

		if ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
		}

		return '';
	}

	/**
	 * Read the X-WPE-Ability-HMAC header from $_SERVER.
	 *
	 * @return string
	 */
	private function extract_hmac_header(): string {
		if ( ! isset( $_SERVER[ self::HMAC_HEADER ] ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $_SERVER[ self::HMAC_HEADER ] ) );
	}

	/**
	 * Read the raw, unparsed request body — must happen before any code
	 * parses it as JSON/form data, so the hashed bytes are exactly what
	 * ai-gateway transmitted.
	 *
	 * @return string
	 */
	private function raw_request_body(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- php://input is not a filesystem path; this is the documented way to read a raw request body.
		$body = file_get_contents( 'php://input' );

		return false === $body ? '' : $body;
	}
}
