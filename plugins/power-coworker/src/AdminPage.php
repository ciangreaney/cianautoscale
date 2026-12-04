<?php
/**
 * The "WP Agent" admin page (React mount point).
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Coworker\Rest\Controller;

/**
 * Registers the WP Agent admin page and enqueues its React app, handing the app
 * its REST root, nonce, and bootstrap data.
 *
 * @since 0.1.0
 */
class AdminPage {

	/**
	 * This page's menu slug.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'power-coworker';

	/**
	 * Capability required to view the page.
	 *
	 * @var string
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Script/style handle for the app.
	 *
	 * @var string
	 */
	const HANDLE = 'power-coworker-app';

	/**
	 * Style handle for admin-shell overrides (WP chrome outside the React app).
	 *
	 * @var string
	 */
	const ADMIN_HANDLE = 'power-coworker-admin';

	/**
	 * Register the admin menu and asset hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'admin_body_class', array( $this, 'add_admin_body_class' ) );
	}

	/**
	 * Whether an admin hook suffix (or screen id) identifies the Coworker page.
	 *
	 * WordPress derives a submenu's hook suffix from the *translated* parent menu
	 * title — `get_plugin_page_hookname()` builds
	 * `sanitize_title( $admin_page_hooks[ $parent ] ) . '_page_' . $slug`, and the
	 * hub registers its parent with `Power_Base::brand_name()`, i.e.
	 * `__( 'Power', 'power-base' )`. Hard-coding `power_page_…` therefore matched
	 * only on English installs; everywhere else assets never enqueued and the page
	 * rendered blank. The prefix also changes with how the page is registered
	 * (`toplevel_page_…` when standalone).
	 *
	 * Match on the suffix instead, which is stable across both. The menu slug is
	 * ours alone, so `*_page_power-coworker` cannot collide.
	 *
	 * @param string $hook_suffix Admin page hook suffix or screen id.
	 *
	 * @return bool
	 */
	private function is_coworker_screen( string $hook_suffix ): bool {
		$needle = '_page_' . self::MENU_SLUG;
		$offset = strlen( $hook_suffix ) - strlen( $needle );

		// `>= 0`, not `> 0`: a parent menu title that sanitizes to an empty string
		// yields a bare `_page_<slug>` suffix, and rejecting that would reinstate the
		// blank admin page this match exists to prevent. A negative offset would also
		// make strpos() search from the end (ValueError past the string length).

		return $offset >= 0 && strpos( $hook_suffix, $needle, $offset ) === $offset;
	}

	/**
	 * Append a stable body class on the Coworker screen.
	 *
	 * The screen-specific class WordPress generates depends on how the page is
	 * registered: `toplevel_page_power-coworker` standalone, but a
	 * parent-derived class (e.g. `*_page_power-coworker`) when nested as a
	 * Hub submenu. Admin-shell CSS needs one selector that holds in both cases.
	 *
	 * @param string $classes Space-separated admin body classes.
	 *
	 * @return string Body classes with the Coworker class appended on our screen.
	 */
	public function add_admin_body_class( string $classes ): string {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return $classes;
		}

		$screen = get_current_screen();
		if ( null === $screen || ! $this->is_coworker_screen( (string) $screen->id ) ) {
			return $classes;
		}

		return trim( $classes . ' power-coworker-page' );
	}

	/**
	 * Render the page shell and React mount point.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'power-coworker' ) );
		}

		echo '<div id="power-coworker-root"></div>';
	}

	/**
	 * Enqueue the app on its own page only.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( ! $this->is_coworker_screen( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_style(
			self::ADMIN_HANDLE,
			POWER_COWORKER_PLUGIN_URL . 'admin/css/power-coworker-admin.css',
			array(),
			POWER_COWORKER_VERSION
		);

		// Only localize when the script actually registered. If build/app.js (or
		// app.asset.php) is missing, enqueue_app() returns false without the handle,
		// and wp_localize_script() would target a non-existent script — matching the
		// guard in Popout.php.
		if ( Assets::enqueue_app( self::HANDLE, 'app' ) ) {
			Assets::enqueue_abilities_bridge( self::HANDLE . '-abilities' );
			wp_localize_script( self::HANDLE, 'powerCoworker', self::bootstrap_data() );
		}
	}

	/**
	 * The PHP→JS bootstrap payload shared by the app and the popout.
	 *
	 * @return array<string, mixed>
	 */
	public static function bootstrap_data(): array {
		return array(
			'restUrl'             => esc_url_raw( rest_url( Controller::REST_NAMESPACE ) ),
			'nonce'               => wp_create_nonce( 'wp_rest' ),
			'adminUrl'            => esc_url_raw( admin_url() ),
			'pageUrl'             => esc_url_raw( admin_url( 'admin.php?page=' . self::MENU_SLUG ) ),
			'siteName'            => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'siteUrl'             => esc_url_raw( home_url() ),
			// Whether Advanced Custom Fields is active, so ACF-specific agent
			// templates can be shown only when relevant.
			'acfActive'           => class_exists( 'ACF' ),
			// Browser-reachable AI gateway base URL, so the chat can call the events
			// API directly with a browser session token (bypassing the WP proxy).
			// Empty when unavailable, in which case the app falls back to the proxy.
			'gatewayUrl'          => self::browser_gateway_url(),
			// Knowledge Base REST base (a different namespace) so the first-run flow
			// can enable indexing and poll status with the same wp_rest nonce.
			'kbRestUrl'           => esc_url_raw( rest_url( 'wpe-kb/v1' ) ),
			// The Power Hub homepage (when Hub is present), used after a debug
			// reset so the user can re-run onboarding from the top.
			'hubUrl'              => esc_url_raw( \Power_Base::overview_url() ),
			// Mirrors Controller::site_client_id(), option fallback included: if the
			// two disagree the REST layer serves a registered site while the app
			// reports it unconnected and namespaces its cached data under a
			// URL-derived key instead of the client id.
			'clientId'            => function_exists( 'wpe_auth_get_client_id' )
				? (string) wpe_auth_get_client_id()
				: (string) get_option( 'wpe_auth_client_id', '' ),
			// Remembered canonical agent id so the popout can GET it on open
			// and drop the durable flag when the gateway returns 404.
			'popoutAgentId'       => PopoutAvailability::remembered_agent_id(),
			// Deep link into Console Coworker with the MCP connection modal
			// already open. Empty when the console base URL is unavailable, in
			// which case the app hides the button rather than linking nowhere.
			'connectMcpUrl'       => self::connect_mcp_url(),
			// Exposes debug-only affordances (e.g. the Health tab reset buttons),
			// mirroring the kb-settings WPE_HUB_DEBUG convention.
			'debug'               => defined( 'WPE_HUB_DEBUG' ) && WPE_HUB_DEBUG,
			'newRelicEnvironment' => self::new_relic_environment(),
		);
	}

	/**
	 * Select the New Relic application for this plugin distribution channel.
	 *
	 * Staging ZIPs are stamped with the staging PIS update source, and only CI
	 * stamps it, so the client reports staging telemetry even though staging
	 * sites define WPE_HUB_DEBUG. Production ZIPs and the source tree both fall
	 * through to the production source, so local development is separated from a
	 * production install client-side through the existing debug flag.
	 *
	 * @return string New Relic environment name.
	 */
	private static function new_relic_environment(): string {
		if (
			defined( 'POWER_UPDATE_SOURCE' )
			&& is_string( POWER_UPDATE_SOURCE )
			&& false !== strpos( POWER_UPDATE_SOURCE, 'wp-product-info-staging.wpesvc.net' )
		) {
			return 'staging';
		}

		return 'production';
	}

	/**
	 * Build the Console Coworker deep link that opens the "Connect to Claude or
	 * MCP" modal on arrival.
	 *
	 * Prefers the project-scoped route so the link lands on the same project
	 * this site is bound to. When the site has no project association, the
	 * project-agnostic `/coworker` route is used and the console resolves the
	 * default project, carrying the query string across its redirect.
	 *
	 * The owning account travels with the link. The console remembers the last
	 * account a user selected, so a multi-account user arriving from a site in
	 * a different account would otherwise pair this project with the wrong
	 * account and every gateway call would fail as cross-account.
	 *
	 * @since 0.5.0
	 *
	 * @return string Absolute console URL, or '' when the console base is unknown.
	 */
	private static function connect_mcp_url(): string {
		if ( ! class_exists( '\WpeAuthCore' ) ) {
			return '';
		}

		$console = untrailingslashit( (string) \WpeAuthCore::console_url() );
		if ( '' === $console ) {
			return '';
		}

		$project = function_exists( 'wpe_auth_get_project_id' ) ? wpe_auth_get_project_id() : '';
		$path    = '' !== $project
			? '/projects/' . rawurlencode( $project ) . '/coworker'
			: '/coworker';

		$args    = array( 'connect' => 'mcp' );
		$account = sanitize_text_field( (string) get_option( 'wpe_auth_account_id', '' ) );
		if ( '' !== $account ) {
			$args['account'] = $account;
		}

		return esc_url_raw( add_query_arg( $args, $console . $path ) );
	}

	/**
	 * Resolve the browser-reachable AI gateway base URL (no trailing slash).
	 *
	 * Prefers the validated `wpe_ai_gateway_public_url` option (local dev, set via
	 * Docker Compose) so the browser can reach the gateway on a host that differs
	 * from the server-internal one; otherwise falls back to the server-controlled
	 * `POWER_AI_GATEWAY_URL` constant. Returns '' when neither is available, which
	 * makes the app keep using the WP proxy for events.
	 *
	 * @return string Gateway base URL, or '' when unavailable.
	 */
	private static function browser_gateway_url(): string {
		$public = (string) get_option( 'wpe_ai_gateway_public_url', '' );
		if ( '' !== $public && class_exists( '\WpeAuthCoreUrlValidator' ) ) {
			$validated = \WpeAuthCoreUrlValidator::validate( $public, 'gateway' );
			if ( ! is_wp_error( $validated ) ) {
				return esc_url_raw( untrailingslashit( (string) $validated ) );
			}
		}

		if ( defined( 'POWER_AI_GATEWAY_URL' ) && is_string( POWER_AI_GATEWAY_URL ) && '' !== POWER_AI_GATEWAY_URL ) {
			return esc_url_raw( untrailingslashit( POWER_AI_GATEWAY_URL ) );
		}

		return '';
	}
}
