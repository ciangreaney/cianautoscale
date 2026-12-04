<?php
/**
 * Embeddable connect widget for WPE Auth Core.
 *
 * Owns the off-platform PKCE + DCR connect sequence: builds the
 * authorize URL, persists per-state verifiers, and processes the
 * callback after the user consents at oauth-ext.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;


/**
 * Class Connect
 *
 * Renders an inline connect link, kicks off the PKCE flow on click,
 * and handles the callback redirected back from oauth-ext. The callback
 * is recognized by the presence of `code` + `state` on the configured
 * settings page plus a matching unconsumed PKCE state transient — no
 * custom query-arg discriminator is required to survive transit through
 * an external authorization server.
 *
 * When no plugin overrides the page slug via the
 * `wpe_auth_core_connect_page` filter, a hidden fallback admin page
 * (`wpe-auth-connect`) is registered automatically so the OAuth flow
 * works out of the box without Hub.
 */
class Connect {

	/**
	 * Singleton instance.
	 *
	 * @var Connect|null
	 */
	private static $instance = null;

	/**
	 * Nonce action for the connect start link.
	 *
	 * @var string
	 */
	const CONNECT_NONCE_ACTION = 'wpe_auth_core_connect';

	/**
	 * The capability required to initiate the connect flow.
	 *
	 * @var string
	 */
	const REQUIRED_CAPABILITY = 'manage_options';

	/**
	 * Query argument that triggers the start handler on admin_init.
	 *
	 * @var string
	 */
	const START_QUERY_ARG = 'wpe_oauth_start';

	/**
	 * Query argument that carries the originating page URL through
	 * the PKCE flow so the user is sent back to where they clicked
	 * "Connect" after OAuth completes.
	 *
	 * @var string
	 */
	const RETURN_TO_QUERY_ARG = 'wpe_oauth_return_to';

	/**
	 * Default page slug for the OAuth ingress/egress.
	 *
	 * Plugins that embed the connect widget on a different page can
	 * override the redirect target via the `wpe_auth_core_connect_page`
	 * filter. Hub overrides this to `wpe-auth-settings`.
	 *
	 * @var string
	 */
	const DEFAULT_PAGE_SLUG = 'wpe-auth-connect';

	/**
	 * PKCE state-bound transient prefix.
	 *
	 * @var string
	 */
	const STATE_TRANSIENT_PREFIX = 'wpe_auth_pkce_';

	/**
	 * PKCE state lifetime in seconds.
	 *
	 * @var int
	 */
	const STATE_TTL = 600;

	/**
	 * Returns the singleton instance.
	 *
	 * @return Connect
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {
	}

	/**
	 * Register the start/callback handlers and fallback admin page.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'admin_init', array( $this, 'handle_oauth_start' ) );
		add_action( 'admin_init', array( $this, 'handle_oauth_callback' ) );
		add_action( 'admin_menu', array( $this, 'register_connect_page' ) );
	}

	/**
	 * Register the hidden fallback admin page used as the OAuth
	 * ingress/egress when no plugin provides its own page.
	 *
	 * @return void
	 */
	public function register_connect_page() {
		$hook = add_submenu_page(
			'',
			__( 'WP Engine Connect', 'wpe-auth-core' ),
			'',
			self::REQUIRED_CAPABILITY,
			self::DEFAULT_PAGE_SLUG,
			array( $this, 'render_connect_page' )
		);

		if ( false !== $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handle_connect_page_load' ) );
		}
	}

	/**
	 * Redirect away from the hidden fallback page.
	 *
	 * The callback handler redirects directly to return_to after OAuth,
	 * so this page is only reached on direct visits or edge cases. When
	 * a validated return_to query arg is present (e.g. an admin reloaded
	 * the URL after the picker render flag was stripped) prefer it over
	 * the admin dashboard.
	 *
	 * @return void
	 */
	public function handle_connect_page_load() {
		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wpe-auth-core' ) );
		}

		// If this is a picker render request, let the render callback handle it.
		if ( Core::instance()->project_picker()->should_render() ) {
			// Hidden pages (parent_slug='') don't populate $menu, so
			// get_admin_page_title() returns null and admin-header.php's
			// strip_tags($title) emits a PHP 8.1+ deprecation that breaks
			// later header() calls. Seed $title before admin-header.php runs.
			global $title;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- intentional: seeding $title for admin-header.php on a hidden page.
			$title = __( 'WP Engine Connect', 'wpe-auth-core' );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing; validated as same-origin admin URL below.
		$raw_return_to = isset( $_GET[ self::RETURN_TO_QUERY_ARG ] ) ? sanitize_url( wp_unslash( $_GET[ self::RETURN_TO_QUERY_ARG ] ) ) : '';
		$return_to     = self::validate_return_to( $raw_return_to );

		wp_safe_redirect( '' !== $return_to ? $return_to : admin_url() );
		exit;
	}
	/**
	 * Render the lib's standalone connect page.
	 *
	 * When Power is active, mounts the host admin shell; otherwise shows a
	 * minimal fallback message.
	 *
	 * @return void
	 */
	public function render_connect_page() {
		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return;
		}

		if ( defined( 'POWER_HUB_PLUGIN_DIR' ) ) {
			echo '<div id="power-hub-root"></div>';
			return;
		}

		echo '<div class="wrap"><p>' . esc_html__( 'Connect processing requires a host plugin with admin UI.', 'wpe-auth-core' ) . '</p></div>';
	}


	/**
	 * Render the lib's standalone connect page.
	 *
	 * Currently this only handles the project-picker render. The page
	 * is otherwise just a load-time bounce (see handle_connect_page_load).
	 *
	 * @return void
	 */

	/**
	 * Render connect-related admin notices from transients.
	 *
	 * Skips rendering on a plugin's own settings page (e.g. Hub's
	 * wpe-auth-settings) where that plugin handles notices itself.
	 *
	 * @return void
	 */

	/**
	 * Build the URL that begins the PKCE flow.
	 *
	 * The link points back at the WordPress admin so the start handler
	 * can generate a fresh PKCE verifier per click and immediately
	 * wp_redirect() the user to the oauth-ext authorize endpoint.
	 *
	 * @param string|null $return_to Admin URL to redirect to after
	 *                               OAuth completes. When null the
	 *                               current admin page is detected
	 *                               automatically.
	 * @return string
	 */
	public static function start_url( $return_to = null ): string {
		/**
		 * Filter the admin page slug that hosts the connect start handler.
		 *
		 * @param string $slug Default: Connect::DEFAULT_PAGE_SLUG.
		 */
		$slug = apply_filters( 'wpe_auth_core_connect_page', self::DEFAULT_PAGE_SLUG );

		$url = admin_url( 'admin.php?page=' . rawurlencode( $slug ) . '&' . self::START_QUERY_ARG . '=1' );

		if ( null === $return_to && is_admin() ) {
			$return_to = self::detect_current_admin_url();
		}

		if ( null !== $return_to && '' !== $return_to ) {
			$url = add_query_arg( self::RETURN_TO_QUERY_ARG, $return_to, $url );
		}

		// Build the nonce URL without HTML encoding. wp_nonce_url()
		// wraps the result in esc_html(), which converts & to &amp;.
		// That is correct for direct HTML output but breaks when the
		// URL is embedded in a JSON payload (the Connector admin page
		// serialises this via wp_json_encode). Callers that output to
		// HTML use esc_url() which handles encoding at that layer.
		return add_query_arg( '_wpnonce', wp_create_nonce( self::CONNECT_NONCE_ACTION ), $url );
	}

	/**
	 * Detect the current admin page URL for use as return_to.
	 *
	 * Uses $GLOBALS['pagenow'] as the script name (e.g. options-general.php,
	 * tools.php, admin.php) and preserves the ?page= query arg when present
	 * so sub-screens like `options-general.php?page=foo` round-trip
	 * correctly. Falls back to the dashboard when neither is available.
	 *
	 * @return string
	 */
	private static function detect_current_admin_url() {
		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only detection of current page.
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';

		if ( '' === $pagenow ) {
			return '' !== $page
				? admin_url( 'admin.php?page=' . rawurlencode( $page ) )
				: admin_url();
		}

		$path = $pagenow;
		if ( '' !== $page ) {
			$path .= '?page=' . rawurlencode( $page );
		}

		return admin_url( $path );
	}

	/**
	 * Validate a same-origin admin return_to URL.
	 *
	 * Rejects values that do not resolve to a path inside admin_url(),
	 * including percent-encoded `..` traversal sequences that the browser
	 * would normalize after a Location redirect.
	 *
	 * @param string $raw Raw (already sanitized) URL from the request.
	 * @return string Validated URL, or empty string when validation fails.
	 */
	private static function validate_return_to( string $raw ): string {
		if ( '' === $raw ) {
			return '';
		}

		return self::is_valid_admin_url( $raw ) ? $raw : '';
	}

	/**
	 * Whether $raw is a safe same-origin admin URL for redirect.
	 *
	 * Checks scheme, userinfo, host (case-insensitive), port, and path prefix
	 * plus percent-encoded and backslash-normalised traversal segments.
	 *
	 * @param string $raw Sanitized URL candidate.
	 * @return bool
	 */
	private static function is_valid_admin_url( string $raw ): bool {
		$parsed = wp_parse_url( $raw );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || empty( $parsed['path'] ) ) {
			return false;
		}

		$admin = admin_url();

		// Reject non-matching schemes (blocks javascript:, data:, http: on https sites).
		if ( ( $parsed['scheme'] ?? '' ) !== wp_parse_url( $admin, PHP_URL_SCHEME ) ) {
			return false;
		}

		// Reject userinfo (user:pass@host) — credential-embedding bypass.
		if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
			return false;
		}

		// Case-insensitive host comparison (RFC 1035 hostnames are case-insensitive).
		if ( 0 !== strcasecmp( (string) wp_parse_url( $admin, PHP_URL_HOST ), $parsed['host'] ) ) {
			return false;
		}

		// Port normalisation: null means the scheme default (443/https, 80/http).
		$admin_scheme = (string) wp_parse_url( $admin, PHP_URL_SCHEME );
		$default_port = 'https' === $admin_scheme ? 443 : 80;
		$admin_port   = (int) ( wp_parse_url( $admin, PHP_URL_PORT ) ?? $default_port );
		$url_port     = (int) ( $parsed['port'] ?? $default_port );
		if ( $url_port !== $admin_port ) {
			return false;
		}

		// Decode percent-encoded segments and normalise backslashes before checking
		// the path prefix, catching /wp-admin/%2E%2E/ and /wp-admin/\../ variants.
		$admin_path   = (string) wp_parse_url( $admin, PHP_URL_PATH );
		$decoded_path = str_replace( '\\', '/', rawurldecode( $parsed['path'] ) );

		return 0 === stripos( $decoded_path, $admin_path )
			&& false === strpos( $decoded_path, '/../' )
			&& '/..' !== substr( $decoded_path, -3 );
	}

	/**
	 * Enqueue the connect button stylesheet.
	 *
	 * Safe to call multiple times — assets are only enqueued once.
	 *
	 * @return void
	 */

	/**
	 * Render the branded "Connect to WP Engine" link.
	 *
	 * The element is an anchor tag, not a button — the click navigates the
	 * top-level browser window to the start handler, which immediately
	 * redirects to oauth-ext.
	 *
	 * @param string|null $return_to Admin URL to return to after OAuth.
	 *                               When null the current page is detected
	 *                               automatically.
	 * @return void
	 */

	/**
	 * Begin the PKCE authorize flow: persist verifier, redirect to oauth-ext.
	 *
	 * @return void
	 */
	public function handle_oauth_start() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked below.
		if ( empty( $_GET[ self::START_QUERY_ARG ] ) ) {
			return;
		}

		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return;
		}

		check_admin_referer( self::CONNECT_NONCE_ACTION );

		if ( Core::instance()->pending_connect()->exists() ) {
			// Already mid-connect — restart would orphan the just-registered DCR client.
			$this->redirect_to_picker();
		}

		// Capture return_to before the PKCE redirect. Validated as a
		// same-origin admin URL so it cannot be used for open redirects.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce verified above via check_admin_referer.
		$raw_return_to = isset( $_GET[ self::RETURN_TO_QUERY_ARG ] ) ? sanitize_url( wp_unslash( $_GET[ self::RETURN_TO_QUERY_ARG ] ) ) : '';
		$return_to     = self::validate_return_to( $raw_return_to );

		$discovery              = Core::instance()->discovery();
		$authorization_endpoint = $discovery->authorization_endpoint();

		if ( is_wp_error( $authorization_endpoint ) ) {
			$this->redirect_with_error( $authorization_endpoint->get_error_message(), $return_to );
			return;
		}

		$verifier  = Pkce::generate_verifier();
		$challenge = Pkce::derive_challenge( $verifier );
		$state     = Pkce::generate_state();
		$redirect  = $this->callback_url();

		set_transient(
			self::STATE_TRANSIENT_PREFIX . $state,
			array(
				'verifier'     => $verifier,
				'redirect_uri' => $redirect,
				'return_to'    => $return_to,
			),
			self::STATE_TTL
		);

		// No client_id is sent: the DCR bootstrap leg uses oauth-ext's
		// anonymous PKCE path. Identity is established by the per-site
		// client minted by the subsequent /register call.
		$authorize_args = array(
			'response_type'         => 'code',
			'redirect_uri'          => $redirect,
			'state'                 => $state,
			'code_challenge'        => $challenge,
			'code_challenge_method' => 'S256',
			'scope'                 => Core::OAUTH_EXT_SCOPE,
		);

		$authorize_url = self::append_query_args( $authorization_endpoint, $authorize_args );

		// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Authorization endpoint is an external oauth-ext URL.
		wp_redirect( $authorize_url );
		exit;
	}

	/**
	 * Handle the redirect back from oauth-ext after the user has consented.
	 *
	 * Recognizes a callback by the presence of `code` + `state` (or `error`)
	 * on the configured connect page. The `state` value is then validated
	 * against an unconsumed PKCE state transient — that transient is the
	 * authoritative routing + CSRF primitive, so no custom query-arg
	 * discriminator is required to survive transit through oauth-ext.
	 *
	 * @return void
	 */
	public function handle_oauth_callback() {
		if ( ! $this->looks_like_oauth_callback() ) {
			return;
		}

		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth callback; CSRF protection via state token.
		if ( isset( $_GET['error'] ) ) {
			$this->handle_oauth_error_response();
			return;
		}

		if ( ! isset( $_GET['code'], $_GET['state'] ) ) {
			return;
		}

		$state = sanitize_text_field( wp_unslash( $_GET['state'] ) );
		$code  = sanitize_text_field( wp_unslash( $_GET['code'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$stored = get_transient( self::STATE_TRANSIENT_PREFIX . $state );

		if ( ! is_array( $stored ) || empty( $stored['verifier'] ) || empty( $stored['redirect_uri'] ) ) {
			$this->redirect_with_error( __( 'Invalid or expired state token. Please try connecting again.', 'wpe-auth-core' ) );
			return;
		}

		delete_transient( self::STATE_TRANSIENT_PREFIX . $state );

		$return_to = ! empty( $stored['return_to'] ) ? (string) $stored['return_to'] : '';

		$result = Core::instance()->register()->complete_oauth_handshake(
			$code,
			(string) $stored['verifier'],
			(string) $stored['redirect_uri']
		);

		if ( is_wp_error( $result ) ) {
			$this->redirect_with_error( $result->get_error_message(), $return_to );
			return;
		}

		// Stash return_to in pending so the picker's handle_submit can
		// redirect there on /sites success (return_to threading from BEES-165).
		if ( '' !== $return_to ) {
			$pending = Core::instance()->pending_connect()->load();
			if ( null !== $pending ) {
				$pending['return_to'] = $return_to;
				Core::instance()->pending_connect()->store( $pending );
			}
		}

		$this->redirect_to_picker();
	}

	/**
	 * Handle an oauth-ext error callback (`?error=...`).
	 *
	 * Extracts the error description, recovers the original return_to from
	 * the state transient (if present), and redirects the operator back to
	 * the connect page with a translated error notice.
	 *
	 * Split from {@see handle_oauth_callback()} to keep the orchestrator's
	 * cognitive complexity within the project budget (<=15).
	 *
	 * @return void
	 */
	private function handle_oauth_error_response(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- OAuth callback; CSRF protection via state token.
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		$desc  = isset( $_GET['error_description'] )
			? sanitize_text_field( wp_unslash( $_GET['error_description'] ) )
			: $error;

		$return_to = '';
		if ( isset( $_GET['state'] ) ) {
			$err_state  = sanitize_text_field( wp_unslash( $_GET['state'] ) );
			$err_stored = get_transient( self::STATE_TRANSIENT_PREFIX . $err_state );
			if ( is_array( $err_stored ) && ! empty( $err_stored['return_to'] ) ) {
				$return_to = (string) $err_stored['return_to'];
			}
			delete_transient( self::STATE_TRANSIENT_PREFIX . $err_state );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$this->redirect_with_error(
			sprintf(
				/* translators: %s: error description from oauth-ext */
				__( 'Authorization failed: %s', 'wpe-auth-core' ),
				$desc
			),
			$return_to
		);
	}

	/**
	 * Compute the callback URL passed to oauth-ext as redirect_uri.
	 *
	 * Identical to the settings page URL: oauth-ext will redirect the
	 * browser back here with `?code=…&state=…` appended, and
	 * handle_oauth_callback() recognizes the request from those params.
	 *
	 * @return string
	 */
	private function callback_url(): string {
		return $this->settings_url();
	}

	/**
	 * Detect a request that looks like an oauth-ext callback.
	 *
	 * A callback must be a GET on the configured connect page that is not
	 * itself the start request and that carries either an `error` or both
	 * `code` and `state`. The state transient lookup downstream is what
	 * distinguishes a genuine callback we initiated from a stray visit
	 * with leftover query args; this gate just keeps the page from
	 * processing every admin request.
	 *
	 * @return bool
	 */
	private function looks_like_oauth_callback(): bool {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
			return false;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Routing check only; CSRF protection is the state transient validated in handle_oauth_callback().
		if ( ! empty( $_GET[ self::START_QUERY_ARG ] ) ) {
			return false;
		}

		/** This filter is documented in callback_url(). */
		$slug = apply_filters( 'wpe_auth_core_connect_page', self::DEFAULT_PAGE_SLUG );
		$page = isset( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( $page !== $slug ) {
			return false;
		}

		if ( isset( $_GET['error'] ) ) {
			return true;
		}

		return isset( $_GET['code'], $_GET['state'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Append query args to a URL using RFC 3986 percent-encoding.
	 *
	 * Unlike WordPress's add_query_arg(), this encodes values that
	 * contain URL-reserved characters (notably the `?`, `&`, and `=`
	 * inside a redirect_uri), so an OAuth server that strictly parses
	 * its own query string sees the intended values intact.
	 *
	 * @param string               $url  Base URL, with or without an existing query string.
	 * @param array<string, mixed> $args Key/value pairs to append.
	 * @return string
	 */
	private static function append_query_args( string $url, array $args ): string {
		if ( empty( $args ) ) {
			return $url;
		}

		$separator = ( false === strpos( $url, '?' ) ) ? '?' : '&';

		return $url . $separator . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Redirect with an error transient set.
	 *
	 * @param string $message   Error message to display.
	 * @param string $return_to Admin URL to redirect to. Falls back to settings_url().
	 * @return void
	 */
	private function redirect_with_error( string $message, string $return_to = '' ) {
		set_transient( 'wpe_auth_admin_error_' . get_current_user_id(), $message, 60 );
		$url = '' !== $return_to ? $return_to : $this->settings_url();
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Redirect to the settings page with the picker branch query arg set.
	 *
	 * @return void
	 */
	private function redirect_to_picker() {
		$base = $this->settings_url();
		$sep  = ( false === strpos( $base, '?' ) ) ? '?' : '&';
		wp_safe_redirect( $base . $sep . ProjectPicker::QUERY_ARG . '=1' );
		exit;
	}

	/**
	 * Compute the settings page URL used for post-callback redirects.
	 *
	 * @return string
	 */
	private function settings_url(): string {
		/** This filter is documented above. */
		$slug = apply_filters( 'wpe_auth_core_connect_page', self::DEFAULT_PAGE_SLUG );

		return admin_url( 'admin.php?page=' . rawurlencode( $slug ) );
	}
}
