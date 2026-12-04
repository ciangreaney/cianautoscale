<?php
/**
 * "Connect WordPress Account" consent-flow admin-post handlers.
 *
 * Implements the per-(Okta user, site) consent grant: a Level 2 grant, distinct
 * from (and requiring) the existing Level 1 site-level "Connect" flow that
 * Connect implements. Any logged-in WP user may start this flow
 * for themselves; it is not gated behind manage_options, since that is the
 * site-level connect's (higher-privilege) actor, not this per-individual one.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Consent
 */
class Consent {
	/**
	 * Browser-facing WordPress URL seeded by compose.yaml.
	 *
	 * @var string
	 */
	const LOCAL_DOCKER_SITE_URL = 'http://localhost:8888';

	/**
	 * Internal ai-gateway URL seeded by compose.yaml.
	 *
	 * @var string
	 */
	const LOCAL_DOCKER_GATEWAY_URL = 'http://ai-gateway:8082';

	/**
	 * Constant containing the expected browser-facing local WordPress URL.
	 *
	 * @var string
	 */
	const LOCAL_SITE_URL_CONSTANT = 'WPE_AUTH_LOCAL_SITE_URL';

	/**
	 * Constant containing the expected Docker-internal local gateway URL.
	 *
	 * @var string
	 */
	const LOCAL_GATEWAY_URL_CONSTANT = 'WPE_AUTH_LOCAL_GATEWAY_URL';


	/**
	 * Admin-post action name to start the flow.
	 *
	 * @var string
	 */
	const ACTION_START = 'wpe_auth_connect_wordpress_account';

	/**
	 * Admin-post action name for the console-to-wp-admin callback.
	 *
	 * @var string
	 */
	const ACTION_CALLBACK = 'wpe_auth_connect_wordpress_account_callback';

	/**
	 * Admin.php query action for a deliberate, nonce-less remote trigger.
	 *
	 * Used when the console opens (or redirects) the user's browser to wp-admin
	 * to start Level 2 without a prior in-plugin click. Intentionally omits a
	 * nonce so a cross-origin console can construct a stable URL; see
	 * maybe_handle_remote_trigger() for the CSRF tradeoff.
	 *
	 * @var string
	 */
	const TRIGGER_ACTION = 'trigger_wp_connection';

	/**
	 * Nonce action for starting the flow.
	 *
	 * @var string
	 */
	const NONCE_ACTION = 'wpe_auth_connect_wordpress_account_start';

	/**
	 * Nonce field name.
	 *
	 * @var string
	 */
	const NONCE_FIELD = 'wpe_auth_connect_wordpress_account_nonce';

	/**
	 * Transient key prefix for the state token, keyed to the initiating
	 * session. TTL must survive an interactive Okta login (MFA, account
	 * picker) — a bare redirect round-trip is not the bound; too short a TTL
	 * makes the flow fail spuriously for anyone not already logged into
	 * console.
	 *
	 * @var string
	 */
	const STATE_TRANSIENT_PREFIX = 'wpe_auth_cwa_state_';

	/**
	 * State-token transient TTL, in seconds.
	 *
	 * @var int
	 */
	const STATE_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Required typ claim for a consent proof.
	 *
	 * @var string
	 */
	const TYP_CONSENT_PROOF = 'wpe-consent-proof';

	/**
	 * Query arg carrying the signed proof on the callback URL.
	 *
	 * @var string
	 */
	const PROOF_PARAM = 'wpe_auth_proof';

	/**
	 * Post-redirect success query flag for the "Connect WordPress Account" flow.
	 *
	 * @var string
	 */
	const WP_ACCOUNT_CONNECT_SUCCESS_FLAG = 'wpe_auth_cwa_connected';

	/**
	 * Append the post-Level-2 success flag to a redirect URL.
	 *
	 * @param string $url URL to redirect to.
	 *
	 * @return string
	 */
	public static function add_success_flag( string $url ): string {
		return add_query_arg( self::WP_ACCOUNT_CONNECT_SUCCESS_FLAG, '1', $url );
	}

	/**
	 * Per-user meta key marking that this WP user has successfully completed
	 * "Connect WordPress Account" on this site at least once. This is a local,
	 * best-effort UI cache only — ai-gateway's wp_user_connections table is
	 * the actual source of truth for whether a grant is active (it can be
	 * revoked server-side without this site ever finding out). Used to
	 * decide whether to surface the "Connect WordPress Account" prompt in
	 * wp-admin navigation, not to gate anything security-relevant.
	 *
	 * @var string
	 */
	const WP_ACCOUNT_CONNECTED_META_KEY = 'wpe_auth_cwa_connected';

	/**
	 * Core singleton (for client(), gateway_url(), console_url()).
	 *
	 * @var Core
	 */
	private $core;

	/**
	 * JWKS fetch/cache — the consent proof is verified against the same
	 * per-account JWKS the execution path uses; there is no separate trust
	 * anchor for the consent leg.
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
	 * Constructor.
	 *
	 * @param Core          $core   Core singleton.
	 * @param GatewayJwks   $jwks   JWKS fetch/cache.
	 * @param GatewayVerify $verify Verification primitives.
	 */
	public function __construct( Core $core, GatewayJwks $jwks, GatewayVerify $verify ) {
		$this->core   = $core;
		$this->jwks   = $jwks;
		$this->verify = $verify;
	}

	/**
	 * Register admin-post hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'admin_post_' . self::ACTION_START, array( $this, 'handle_start' ) );
		add_action( 'admin_post_' . self::ACTION_CALLBACK, array( $this, 'handle_callback' ) );
		add_action( 'admin_init', array( $this, 'maybe_handle_remote_trigger' ), 1 );

		// Frictionless-but-optional first-connect offer: flag, then render,
		// an optional prompt to
		// start Level 2 for the admin who just completed Level 1 — never an
		// automatic redirect, since not everyone connecting a site wants
		// remote/MCP ability execution.
		//
		// Disabled during WP connection development: the post-site-auth "Connect
		// Now" prompt is not customer-ready yet. Re-enable maybe_flag_first_connect_offer
		// + render_first_connect_offer when the console-side flow ships.
		// add_action( 'wpe_auth_after_registration', array( $this, 'maybe_flag_first_connect_offer' ) );
		// Disabled hook: admin_notices -> render_first_connect_offer..
	}

	/**
	 * Build the nonced admin-post URL that starts the "Connect WordPress Account"
	 * flow. Any settings page can render a link/button pointing here.
	 *
	 * @return string
	 */
	public static function start_url(): string {
		$url = admin_url( 'admin-post.php?action=' . self::ACTION_START );

		return wp_nonce_url( $url, self::NONCE_ACTION, self::NONCE_FIELD );
	}

	/**
	 * Build the nonce-less admin.php URL the console can open to start Level 2.
	 *
	 * Targets the plugin connect page (Power: power-overview via
	 * wpe_auth_core_connect_page). No nonce — the console cannot mint WordPress
	 * nonces cross-origin; initiation-only CSRF risk is documented on
	 * maybe_handle_remote_trigger().
	 *
	 * @return string
	 */
	public static function remote_trigger_url(): string {
		/**
		 * Filter the admin page slug used for auth connect flows.
		 *
		 * @param string $slug Default: Connect::DEFAULT_PAGE_SLUG.
		 */
		$slug = apply_filters( 'wpe_auth_core_connect_page', Connect::DEFAULT_PAGE_SLUG );

		return admin_url( 'admin.php?page=' . rawurlencode( $slug ) . '&action=' . self::TRIGGER_ACTION );
	}

	/**
	 * Whether a WP user has completed "Connect WordPress Account" on this site before
	 * — a local, best-effort cache (see WP_ACCOUNT_CONNECTED_META_KEY) for
	 * deciding whether wp-admin navigation should surface the connect
	 * prompt, not a live check against ai-gateway's actual grant state.
	 *
	 * @param int $wp_user_id WP user id. Defaults to the current user.
	 *
	 * @return bool
	 */
	public static function is_wp_account_connected( int $wp_user_id = 0 ): bool {
		if ( 0 === $wp_user_id ) {
			$wp_user_id = get_current_user_id();
		}

		return '1' === get_user_meta( $wp_user_id, self::WP_ACCOUNT_CONNECTED_META_KEY, true );
	}

	/**
	 * Render a plain "Connect WordPress Account" link. Intended for a settings page to
	 * call directly; only shown when the site itself is already connected
	 * (Level 1), since Level 2 requires Level 1 as a prerequisite.
	 *
	 * @return void
	 */
	public function render_start_link() {
		if ( '' === (string) get_option( 'wpe_auth_client_id', '' ) ) {
			return;
		}

		printf(
			'<a href="%1$s" class="button button-secondary">%2$s</a>',
			esc_url( self::start_url() ),
			esc_html__( 'Connect WordPress Account', 'wpe-auth-core' )
		);
	}

	/**
	 * Start the "Connect WordPress Account" flow: any logged-in user connecting as
	 * themselves — deliberately not gated behind manage_options. Reached by
	 * an explicit "Connect WordPress Account" click — either the standing settings-page
	 * button or the optional first-connect offer notice
	 * (render_first_connect_offer()) — always nonce-verified, since this is
	 * a direct external request.
	 *
	 * @return void
	 */
	public function handle_start() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'You must be logged in to connect as yourself.', 'wpe-auth-core' ), '', array( 'response' => 401 ) );
		}

		$nonce = isset( $_GET[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::NONCE_FIELD ] ) ) : '';

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_die( esc_html__( 'Security check failed.', 'wpe-auth-core' ), '', array( 'response' => 400 ) );
		}

		$this->redirect_to_consent_flow();
	}

	/**
	 * Remote/console entry: admin.php?page=<connect-page>&action=trigger_wp_connection.
	 *
	 * Deliberately nonce-less so the console can open a stable URL in the user's
	 * browser on first use. That accepts a CSRF-on-initiation tradeoff: any site
	 * could cause a logged-in WP user to hit this URL and be redirected toward
	 * console — but it cannot complete a binding without console Okta login,
	 * explicit confirm, and a signed consent proof bound to the initiating WP
	 * session's state token (ADR-011). Rate-limit/spam initiation at the gateway
	 * if this becomes noisy in production.
	 *
	 * @return void
	 */
	public function maybe_handle_remote_trigger() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Intentional nonce-less remote trigger; see method docblock.
		$action = isset( $_GET['action'] ) ? sanitize_text_field( wp_unslash( $_GET['action'] ) ) : '';

		if ( self::TRIGGER_ACTION !== $action ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Page slug match only; no state mutated from other query args.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		/**
		 * Filter the admin page slug used for auth connect flows.
		 *
		 * @param string $slug Default: Connect::DEFAULT_PAGE_SLUG.
		 */
		$expected_page = apply_filters( 'wpe_auth_core_connect_page', Connect::DEFAULT_PAGE_SLUG );

		if ( $expected_page !== $page ) {
			return;
		}

		$this->redirect_to_consent_flow();
	}

	/**
	 * Initiate Level 2 and redirect to console, or back to wp-admin if already bound.
	 *
	 * @return void
	 */
	private function redirect_to_consent_flow() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'You must be logged in to connect as yourself.', 'wpe-auth-core' ), '', array( 'response' => 401 ) );
		}

		if ( self::is_wp_account_connected() ) {
			wp_safe_redirect( $this->post_connect_redirect_url() );
			exit;
		}

		if ( ! $this->site_transport_allows_user_binding() ) {
			$this->redirect_with_error(
				__( 'Connect WordPress Account requires HTTPS. Enable SSL for this site before connecting your WordPress account.', 'wpe-auth-core' )
			);
		}

		$redirect = $this->initiate();

		if ( is_wp_error( $redirect ) ) {
			$this->die_for_initiate_error( $redirect );
		}

		// $redirect targets console — a different host from this WP site — built
		// from the trusted, env-resolved Core::console_url(), not from user
		// input. wp_safe_redirect() would run it through wp_validate_redirect(),
		// which, with no allowed_redirect_hosts entry for the console host,
		// silently downgrades this cross-host redirect to the admin dashboard and
		// breaks the flow. Mirrors the Level 1 connect's external oauth-ext
		// redirect (class-wpe-auth-core-connect.php).
		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Trusted, env-resolved console origin; cross-host by design.
		wp_redirect( $redirect );
		exit;
	}

	/**
	 * Whether Level 2 user binding may carry credentials back to this site.
	 *
	 * HTTPS is always accepted. Plain HTTP is accepted only when local URLs are
	 * explicitly enabled and the site and gateway match the Docker-configured
	 * expected URLs.
	 *
	 * @return bool
	 */
	private function site_transport_allows_user_binding(): bool {
		$site_url = Core::canonical_site_url();
		$site     = wp_parse_url( $site_url );

		if ( false === $site || ! isset( $site['scheme'] ) ) {
			return false;
		}

		if ( 'https' === strtolower( (string) $site['scheme'] ) ) {
			return true;
		}

		if ( 'local' !== wp_get_environment_type() ) {
			return false;
		}

		$gateway_url = (string) get_option( 'wpe_ai_gateway_url', '' );
		if ( '' === $gateway_url ) {
			return false;
		}

		$expected_site_url    = $this->local_url_constant( self::LOCAL_SITE_URL_CONSTANT, self::LOCAL_DOCKER_SITE_URL );
		$expected_gateway_url = $this->local_url_constant( self::LOCAL_GATEWAY_URL_CONSTANT, self::LOCAL_DOCKER_GATEWAY_URL );

		return $expected_site_url === $this->normalized_transport_url( $site_url )
			&& $expected_gateway_url === $this->normalized_transport_url( $gateway_url );
	}

	/**
	 * Read and normalize an expected local URL constant.
	 *
	 * @param string $constant_name Constant name.
	 * @param string $default_url   Default URL for backwards compatibility.
	 *
	 * @return string
	 */
	private function local_url_constant( string $constant_name, string $default_url ): string {
		$url = defined( $constant_name ) ? (string) constant( $constant_name ) : $default_url;

		return $this->normalized_transport_url( $url );
	}

	/**
	 * Normalize a URL for transport-policy comparison.
	 *
	 * @param string $url Absolute site or gateway URL.
	 *
	 * @return string
	 */
	private function normalized_transport_url( string $url ): string {
		return rtrim( strtolower( $url ), '/' );
	}

	/**
	 * Store an admin error and return to the Power Overview/dashboard.
	 *
	 * @param string $message Safe user-facing error message.
	 *
	 * @return void
	 */
	private function redirect_with_error( string $message ) {
		set_transient( 'wpe_auth_admin_error_' . get_current_user_id(), $message, 60 );
		wp_safe_redirect( $this->post_connect_redirect_url() );
		exit;
	}

	/**
	 * Transient key prefix flagging that the just-completed Level 1 connect
	 * should offer an immediate Level 2 opt-in on the next page load.
	 *
	 * @var string
	 */
	const OFFER_TRANSIENT_PREFIX = 'wpe_auth_cwa_offer_';

	/**
	 * TTL for the first-connect offer flag — long enough to survive the
	 * redirect(s) Level 1's own success flow makes, short enough that a
	 * long-idle admin isn't offered a stale prompt on an unrelated later
	 * visit.
	 *
	 * @var int
	 */
	const OFFER_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Mark that the admin who just completed Level 1 should be offered an
	 * immediate, optional Level 2 opt-in — the "Frictionless-but-optional
	 * first-connect offer" (the two levels of connection).
	 * This must never auto-redirect: plenty of admins connecting a site have
	 * no interest in remote/MCP ability execution, so Level 2 is offered,
	 * not forced. The actual prompt is rendered by render_first_connect_offer()
	 * on the next admin page load; accepting it runs the exact same
	 * initiate() flow as a manual "Connect WordPress Account" click.
	 *
	 * @return void
	 */
	public function maybe_flag_first_connect_offer() {
		if ( ! is_user_logged_in() ) {
			return;
		}

		set_transient( self::OFFER_TRANSIENT_PREFIX . get_current_user_id(), true, self::OFFER_TTL );
	}

	/**
	 * Render the optional, dismissible first-connect offer notice, if one is
	 * pending for the current user. Consumes the flag on render — shown at
	 * most once, per PHP-34's idempotency expectations for hook-driven UI.
	 *
	 * @return void
	 */
	public function render_first_connect_offer() {
		$user_id       = get_current_user_id();
		$transient_key = self::OFFER_TRANSIENT_PREFIX . $user_id;

		if ( false === get_transient( $transient_key ) ) {
			return;
		}

		delete_transient( $transient_key );

		printf(
			'<div class="notice notice-info is-dismissible"><p>%1$s <a href="%2$s" class="button button-primary">%3$s</a></p></div>',
			esc_html__( 'In order to use MCP or remotely manage this site via the Power Console, you need to connect your WordPress user to console.', 'wpe-auth-core' ),
			esc_url( self::start_url() ),
			esc_html__( 'Connect Now', 'wpe-auth-core' )
		);
	}

	/**
	 * Record a consent initiation, store the state-token transient for the
	 * current session, and build the console redirect URL. Called by
	 * redirect_to_consent_flow() — every "Connect WordPress Account" entry
	 * (nonced admin-post start, remote admin.php trigger, or the optional
	 * first-connect offer notice) ultimately goes through.
	 *
	 * The redirect carries this site's client_id in the clear (it is not a
	 * secret) alongside the state token; console keys its own calls
	 * on the state token and resolves the site server-side from that record.
	 *
	 * @return string|WP_Error Redirect URL on success, WP_Error on failure.
	 */
	private function initiate() {
		$client_id = (string) get_option( 'wpe_auth_client_id', '' );

		if ( '' === $client_id ) {
			return new WP_Error( 'wpe_auth_cwa_not_connected', __( 'This site is not connected. Connect the site first.', 'wpe-auth-core' ), array( 'status' => 400 ) );
		}

		$token = wpe_auth_get_token();

		if ( is_wp_error( $token ) ) {
			return new WP_Error(
				'wpe_auth_cwa_token_unavailable',
				__( 'Could not start the connect-wp-account flow. Please try again.', 'wpe-auth-core' ),
				array( 'status' => 502 )
			);
		}

		$current_user = wp_get_current_user();
		$state_token  = $this->generate_state_token();

		if ( is_wp_error( $state_token ) ) {
			return $state_token;
		}

		$initiation = $this->core->client()->record_consent_initiation(
			Core::gateway_url(),
			$token,
			array(
				'state_token'   => $state_token,
				'wp_user_login' => $current_user->user_login,
				'wp_user_role'  => (string) ( $current_user->roles[0] ?? '' ),
			)
		);

		if ( is_wp_error( $initiation ) ) {
			return new WP_Error( 'wpe_auth_cwa_initiation_failed', __( 'Could not start the connect-wp-account flow. Please try again.', 'wpe-auth-core' ), array( 'status' => 502 ) );
		}

		set_transient(
			self::STATE_TRANSIENT_PREFIX . $state_token,
			array(
				'wp_user_id'    => get_current_user_id(),
				'session_token' => wp_get_session_token(),
				'created_at'    => time(),
			),
			self::STATE_TTL
		);

		// add_query_arg() URL-encodes values internally, so pass the raw client_id
		// (it can contain characters like `| : /`) — pre-encoding here would
		// double-encode it.
		$console_url = add_query_arg(
			array( 'client_id' => $client_id ),
			trailingslashit( Core::console_url() ) . 'connect-wordpress'
		);

		// Carry the state token in the URL fragment, not the query string. The
		// state token is this flow's single-use consume capability; a fragment is
		// never sent in the Referer header and is not written to server
		// access/proxy logs, so it does not leak through those hops the way a
		// query parameter does (browser history remains; the short TTL bounds
		// it). client_id stays in the query — it is not a secret (ADR-011).
		// Console reads `state` from location.hash.
		return $console_url . '#state=' . rawurlencode( $state_token );
	}

	/**
	 * Handle the callback from console carrying a signed consent proof.
	 *
	 * Verifies the proof, confirms the embedded client_id and state token
	 * match this site and the session that started the flow, and — only
	 * then — resolves the currently logged-in WP user and POSTs the binding
	 * to ai-gateway. Rejects (and logs) a confused-deputy attempt where a
	 * different WP user is now logged in than the one who started the flow.
	 *
	 * @return void
	 */
	public function handle_callback() {
		// No WP nonce is (or can be) verified here: this is an external redirect
		// back from console, which cannot carry one. The request is instead
		// authenticated by the signed consent proof (verify_proof(), below) plus
		// a single-use, session-bound state token — both validated before any
		// side effect (complete_connection()), which together are a stronger
		// anti-CSRF/replay control than a nonce.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authenticated by the signed consent proof + single-use session-bound state token; see comment above.
		$proof = isset( $_GET[ self::PROOF_PARAM ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::PROOF_PARAM ] ) ) : '';

		if ( '' === $proof ) {
			wp_die( esc_html__( 'Missing consent proof.', 'wpe-auth-core' ), '', array( 'response' => 400 ) );
		}

		$verified = $this->verify_proof( $proof );

		if ( is_wp_error( $verified ) ) {
			$code = $verified->get_error_code();

			// A transient JWKS-fetch failure (RETRYABLE_VERIFY_ERROR_CODES) is
			// infrastructure, not a rejected proof; logging it as a failed
			// consent attempt would pollute the audit signal (per that const's
			// docblock). Only record genuine token-merit rejections.
			if ( ! in_array( $code, self::RETRYABLE_VERIFY_ERROR_CODES, true ) ) {
				$this->log_consent_attempt( false, '', '', $code );
			}

			$this->die_for_verify_error( $verified );
		}

		list( $wpe_user_subject, $state_token ) = $verified;

		$transient_key = self::STATE_TRANSIENT_PREFIX . $state_token;
		$pending       = get_transient( $transient_key );

		if ( ! is_array( $pending ) || ! isset( $pending['wp_user_id'], $pending['session_token'] ) ) {
			$this->log_consent_attempt( false, $wpe_user_subject, '', 'state_token_not_found' );
			wp_die( esc_html__( 'This connection request has expired or was already used. Please start again.', 'wpe-auth-core' ), '', array( 'response' => 400 ) );
		}

		// Single-use: delete atomically as part of this successful check,
		// before doing anything else with the pending record, so a leaked
		// callback URL (it carries the proof as a query parameter, which can
		// end up in access logs or browser history) cannot be replayed.
		delete_transient( $transient_key );

		$current_user_id = get_current_user_id();

		if ( 0 === $current_user_id ) {
			wp_die( esc_html__( 'You must be logged in to complete this connection.', 'wpe-auth-core' ), '', array( 'response' => 401 ) );
		}

		if ( (int) $pending['wp_user_id'] !== $current_user_id ) {
			// Confused-deputy case: a different WP user is now logged in
			// than the one who started the flow. Distinguished from the
			// benign "session rotated, same user" case by comparing the
			// recorded wp_user_id (not just the session token) — reject and
			// log.
			$this->log_consent_attempt( false, $wpe_user_subject, (string) $current_user_id, 'confused_deputy_different_user' );
			wp_die( esc_html__( 'The logged-in user changed during this request. Please start the connection again.', 'wpe-auth-core' ), '', array( 'response' => 403 ) );
		}

		if ( wp_get_session_token() !== $pending['session_token'] ) {
			// Benign case: the same person's session legitimately rotated or
			// re-logged-in during the multi-minute Okta round-trip.
			wp_die( esc_html__( 'Your session changed during this request. Please start the connection again.', 'wpe-auth-core' ), '', array( 'response' => 400 ) );
		}

		$this->complete_connection( $wpe_user_subject, $current_user_id, $state_token );
	}

	/**
	 * Verify the consent proof's signature, typ, client_id, and expiry, and
	 * return [wpe_user_subject, state_token] on success.
	 *
	 * @param string $proof Compact JWT consent proof.
	 *
	 * @return array{0: string, 1: string}|WP_Error
	 */
	private function verify_proof( string $proof ) {
		$parsed = $this->verify->parse( $proof );

		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}

		$kid        = isset( $parsed['header']['kid'] ) && is_string( $parsed['header']['kid'] ) ? $parsed['header']['kid'] : '';
		$account_id = (string) get_option( 'wpe_auth_account_id', '' );
		$jwk        = $this->jwks->get_key( $account_id, $kid );

		if ( is_wp_error( $jwk ) ) {
			return $jwk;
		}

		$sig_result = $this->verify->verify_signature( $parsed['signing_input'], $parsed['signature'], $jwk );

		if ( is_wp_error( $sig_result ) ) {
			return $sig_result;
		}

		$claims    = $parsed['claims'];
		$client_id = (string) get_option( 'wpe_auth_client_id', '' );

		$claim_result = $this->verify->validate_claims( $claims, self::TYP_CONSENT_PROOF, $client_id );

		if ( is_wp_error( $claim_result ) ) {
			return $claim_result;
		}

		if ( ! isset( $claims['wpe_user_subject'], $claims['state_token'] ) || ! is_string( $claims['wpe_user_subject'] ) || ! is_string( $claims['state_token'] ) ) {
			return new WP_Error( 'wpe_auth_consent_proof_incomplete', __( 'Consent proof is missing required claims.', 'wpe-auth-core' ) );
		}

		return array( $claims['wpe_user_subject'], $claims['state_token'] );
	}

	/**
	 * Codes from GatewayJwks/WpeAuthCoreGatewayClient that indicate
	 * the JWKS document could not be fetched at all (network/timeout/non-2xx),
	 * as opposed to a fetch that succeeded but rejected the token on its own
	 * merits (e.g. an unrecognized kid). Retrying shortly is the correct
	 * action for these; retrying an unknown-kid or malformed-token failure is
	 * not.
	 *
	 * @var string[]
	 */
	const RETRYABLE_VERIFY_ERROR_CODES = array(
		// Connection-level failure (DNS, refused, timeout) — Client.
		'http_request_failed',
		// ai-gateway reachable but returned a non-2xx (5xx during a deploy/outage)
		// — Client::parse_error_body(). Transient infra, not a token
		// rejection, so retryable; and it must NOT be logged as a rejected proof
		// attempt, which would pollute the audit signal.
		'auth_service_error',
		// ai-gateway returned a 2xx whose body would not JSON-decode — likewise a
		// transient gateway fault, not a token-merit failure.
		'json_decode_failed',
		// 2xx JWKS document missing its keys array — GatewayJwks.
		'wpe_auth_gateway_jwks_bad_response',
	);

	/**
	 * Codes indicating the failure is clock-skew-shaped — the proof's exp/nbf
	 * didn't line up with this server's clock, even accounting for the
	 * verifier's own leeway — as opposed to a cryptographic or identity
	 * failure.
	 *
	 * @var string[]
	 */
	const CLOCK_SKEW_VERIFY_ERROR_CODES = array( 'wpe_auth_gateway_token_expired', 'wpe_auth_gateway_token_not_yet_valid' );

	/**
	 * Render the appropriate wp_die() outcome for a failed verify_proof()
	 * result, distinguishing a transient/retryable failure (JWKS fetch could
	 * not complete) and a clock-skew failure (this server's clock looks wrong)
	 * from every other, non-retryable rejection — rather than collapsing all
	 * three into one generic "invalid proof" 403. Never returns.
	 *
	 * @param WP_Error $error Error returned by verify_proof().
	 *
	 * @return void
	 */
	private function die_for_verify_error( WP_Error $error ) {
		$code = $error->get_error_code();

		if ( in_array( $code, self::RETRYABLE_VERIFY_ERROR_CODES, true ) ) {
			wp_die(
				esc_html__( 'Could not reach WP Engine to verify this connection. Please try again in a moment.', 'wpe-auth-core' ),
				'',
				array( 'response' => 503 )
			);
		}

		if ( in_array( $code, self::CLOCK_SKEW_VERIFY_ERROR_CODES, true ) ) {
			wp_die(
				esc_html__( 'This connection request could not be verified because this site\'s clock appears to be out of sync. Please check the server clock and try again.', 'wpe-auth-core' ),
				'',
				array( 'response' => 400 )
			);
		}

		$this->log_consent_flow_error( 'verify_proof', $error );

		wp_die(
			esc_html__( 'This connection request could not be verified. Please start again.', 'wpe-auth-core' ),
			'',
			array( 'response' => 403 )
		);
	}

	/**
	 * Render wp_die() for a failed consent initiation, logging upstream detail
	 * server-side while showing only safe, caller-authored messages to the user.
	 *
	 * @param WP_Error $error Error returned by initiate().
	 *
	 * @return void
	 */
	private function die_for_initiate_error( WP_Error $error ) {
		$safe_user_messages = array(
			'wpe_auth_cwa_not_connected',
			'wpe_auth_cwa_initiation_failed',
			'wpe_auth_cwa_entropy_unavailable',
		);

		if ( in_array( $error->get_error_code(), $safe_user_messages, true ) ) {
			wp_die(
				esc_html( $error->get_error_message() ),
				'',
				array( 'response' => (int) ( $error->get_error_data()['status'] ?? 502 ) )
			);
		}

		$this->log_consent_flow_error( 'handle_start', $error );

		wp_die(
			esc_html__( 'Could not start the connect-wp-account flow. Please try again.', 'wpe-auth-core' ),
			'',
			array( 'response' => (int) ( $error->get_error_data()['status'] ?? 502 ) )
		);
	}

	/**
	 * Log a consent-flow WP_Error server-side without surfacing upstream text.
	 *
	 * @param string   $context Short label for the call site.
	 * @param WP_Error $error   Error to log.
	 *
	 * @return void
	 */
	private function log_consent_flow_error( string $context, WP_Error $error ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional server-side logging; user sees a generic message.
		error_log(
			sprintf(
				'wpe-auth-core consent (%1$s): %2$s — %3$s',
				$context,
				$error->get_error_code(),
				$error->get_error_message()
			)
		);
	}

	/**
	 * POST the binding to ai-gateway and render a result.
	 *
	 * @param string $wpe_user_subject Verified Okta subject.
	 * @param int    $wp_user_id       Currently logged-in WP user id.
	 * @param string $state_token      State token echoed back for pending-intent correlation.
	 *
	 * @return void
	 */
	private function complete_connection( string $wpe_user_subject, int $wp_user_id, string $state_token ) {
		$token = wpe_auth_get_token();

		if ( is_wp_error( $token ) ) {
			$this->log_consent_attempt( false, $wpe_user_subject, (string) $wp_user_id, 'token_unavailable' );
			$this->log_consent_flow_error( 'complete_connection/token', $token );
			wp_die( esc_html__( 'Could not complete the connection. Please try again.', 'wpe-auth-core' ), '', array( 'response' => 502 ) );
		}

		$user = get_userdata( $wp_user_id );

		$body = array(
			'wpe_user_subject'      => $wpe_user_subject,
			'wp_user_id'            => (string) $wp_user_id,
			'wp_user_login'         => false !== $user ? $user->user_login : '',
			'wp_user_role'          => false !== $user ? (string) ( $user->roles[0] ?? '' ) : '',
			'wp_user_registered_at' => false !== $user ? gmdate( 'c', (int) strtotime( $user->user_registered . ' UTC' ) ) : gmdate( 'c' ),
			'state_token'           => $state_token,
		);

		$result = $this->core->client()->record_wp_user_connection( Core::gateway_url(), $token, $body );

		if ( is_wp_error( $result ) ) {
			$this->log_consent_attempt( false, $wpe_user_subject, (string) $wp_user_id, 'gateway_rejected' );
			wp_die( esc_html__( 'Could not complete the connection. Please try again.', 'wpe-auth-core' ), '', array( 'response' => 502 ) );
		}

		update_user_meta( $wp_user_id, self::WP_ACCOUNT_CONNECTED_META_KEY, '1' );

		// The handshake has just changed this site's connection state on the
		// gateway. Reopen the interval so the page we redirect to beats on
		// load and both sides agree immediately, rather than leaving the site
		// reporting the pre-handshake picture until the hourly window comes
		// round.
		$this->core->heartbeat()->mark_due();

		$this->log_consent_attempt( true, $wpe_user_subject, (string) $wp_user_id, '' );

		// Redirect back into wp-admin with a success flag. Power Overview
		// shows the matching toast when it mounts; if Power is no longer
		// active the flag is a no-op.
		wp_safe_redirect( self::add_success_flag( $this->post_connect_redirect_url() ) );
		exit;
	}

	/**
	 * Where to land the browser after a successful "Connect WordPress Account" bind.
	 * The Extend Hub settings page when wpe-hub is active (it's where the
	 * "Connect WordPress Account" entry point lives), otherwise the plain
	 * wp-admin dashboard.
	 *
	 * @return string
	 */
	private function post_connect_redirect_url(): string {
		if ( defined( 'POWER_HUB_PLUGIN_DIR' ) || defined( 'WPE_HUB_PLUGIN_DIR' ) ) {
			/**
			 * Filter the admin page slug used for auth connect flows.
			 *
			 * @param string $slug Default: Connect::DEFAULT_PAGE_SLUG.
			 */
			$slug = apply_filters( 'wpe_auth_core_connect_page', Connect::DEFAULT_PAGE_SLUG );

			return admin_url( 'admin.php?page=' . $slug );
		}

		return admin_url();
	}

	/**
	 * Fire the audit-logging action hook for a consent bind attempt —
	 * arguably more security-critical than execution logging, since this is
	 * the event an investigator needs to detect a confused-deputy binding
	 * after the fact.
	 *
	 * @param bool   $success          Whether the binding succeeded.
	 * @param string $wpe_user_subject Okta subject involved, if known.
	 * @param string $wp_user_id       WP user id involved, if known.
	 * @param string $reason           Failure reason code, empty on success.
	 *
	 * @return void
	 */
	private function log_consent_attempt( bool $success, string $wpe_user_subject, string $wp_user_id, string $reason ) {
		/**
		 * Fires on every "Connect WordPress Account" consent bind attempt.
		 *
		 * @param array{success: bool, wpe_user_subject: string, wp_user_id: string, reason: string, time: int} $context Attempt details.
		 */
		do_action(
			'wpe_auth_gateway_consent_attempt',
			array(
				'success'          => $success,
				'wpe_user_subject' => $wpe_user_subject,
				'wp_user_id'       => $wp_user_id,
				'reason'           => $reason,
				'time'             => time(),
			)
		);
	}

	/**
	 * Generate a random, URL-safe state token.
	 *
	 * @return string|WP_Error Hex token, or WP_Error if the platform CSPRNG is
	 *                         unavailable (random_bytes() throws) — returned so
	 *                         the caller degrades gracefully rather than fatalling
	 *                         the admin-post request (PHP-21/PHP-59).
	 */
	private function generate_state_token() {
		try {
			return bin2hex( random_bytes( 32 ) );
		} catch ( \Exception $e ) {
			return new WP_Error(
				'wpe_auth_cwa_entropy_unavailable',
				__( 'Could not generate a secure token. Please try again.', 'wpe-auth-core' ),
				array( 'status' => 500 )
			);
		}
	}
}
