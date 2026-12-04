<?php
/**
 * Session + event proxy routes.
 *
 * Thin WordPress glue over the shared agents library's {@see SessionManager}:
 * route registration, capability/nonce, and the WP-specific derivation of the
 * mint user id + request origin. All gateway transport lives in the library, so
 * sessions stay isolated to this WordPress site via the site service token. The
 * browser drives the conversation loop against these routes; client tool results
 * are posted back as `user.tool_result` events.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Rest;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WPE\AI\Agents\Plugin as AgentsLib;
use WPE\AI\Coworker\AdminPage;

/**
 * REST controller exposing the gateway sessions API to the admin app.
 *
 * @since 0.1.0
 */
class Sessions extends Controller {

	/**
	 * Per-minute request cap requested for this plugin's browser session tokens.
	 * The app polls the events API about once a second while awaiting a reply
	 * (see agentLoop POLL_INTERVAL_MS ≈ 60 req/min), so we request headroom above
	 * the library's conservative default. The gateway clamps to its own ceiling.
	 *
	 * @var int
	 */
	const BROWSER_TOKEN_RPM = 90;

	/**
	 * Fields forwarded to the gateway on session create.
	 *
	 * @var string[]
	 */
	const ALLOWED_CREATE_FIELDS = array(
		'agent',
		'agent_id',
		'title',
		'metadata',
		'reasoning_effort',
	);

	/**
	 * Fields forwarded to the gateway on session update.
	 *
	 * @var string[]
	 */
	const ALLOWED_UPDATE_FIELDS = array(
		'title',
		'metadata',
		'reasoning_effort',
	);

	/**
	 * Register session routes.
	 *
	 * @return void
	 */
	public function register(): void {
		$permission = array( $this, 'check_permission' );

		register_rest_route(
			self::REST_NAMESPACE,
			'/sessions',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_sessions' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_session' ),
					'permission_callback' => $permission,
				),
			)
		);

		// Mint a browser session token so the app can call the events API directly
		// against the gateway. Registered before the {session_id} route so this
		// literal path always wins. `session_events` scope is bound to one agent.
		register_rest_route(
			self::REST_NAMESPACE,
			'/sessions/browser-token',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'mint_browser_token' ),
				'permission_callback' => $permission,
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/sessions/(?P<session_id>[A-Za-z0-9_-]+)',
			array(
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_session' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_session' ),
					'permission_callback' => $permission,
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/sessions/(?P<session_id>[A-Za-z0-9_-]+)/events',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_events' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'send_events' ),
					'permission_callback' => $permission,
				),
			)
		);
	}

	/**
	 * GET /sessions — list sessions for the site.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_sessions( WP_REST_Request $request ) {
		$scope = $this->client_id_filter();
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$query  = array();
		$cursor = $request->get_param( 'page' );
		if ( is_string( $cursor ) && '' !== $cursor ) {
			$query['page'] = $cursor;
		}

		// Surface a failed agent lookup as an error, never as an empty list — the
		// browser treats a complete, empty session list as "everything was
		// deleted" and drops the active session plus its cached transcript.
		$site_agent_ids = $this->site_coworker_agent_ids();
		if ( is_wp_error( $site_agent_ids ) ) {
			return $site_agent_ids;
		}

		if ( array() === $site_agent_ids ) {
			return $this->respond( array( 'data' => array() ) );
		}

		if ( 1 === count( $site_agent_ids ) ) {
			$query['agent_id'] = $site_agent_ids[0];
		}

		$result = AgentsLib::instance()->sessions()->list( $query, $this->created_by_filter() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->respond( $this->filter_site_sessions( $result, $site_agent_ids ) );
	}

	/**
	 * POST /sessions — create a session bound to an agent.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_session( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$body   = is_array( $params ) ? $params : array();

		// is_string, not just isset: the body is unvalidated JSON, and casting an
		// array to string raises a warning and yields the literal 'Array', which
		// then 404s as "Agent not found." instead of the intended 400.
		$agent_id = '';
		if ( isset( $body['agent_id'] ) && is_string( $body['agent_id'] ) ) {
			$agent_id = $body['agent_id'];
		} elseif (
			isset( $body['agent'] )
			&& is_array( $body['agent'] )
			&& isset( $body['agent']['id'] )
			&& is_string( $body['agent']['id'] )
		) {
			$agent_id = $body['agent']['id'];
		}

		if ( '' === $agent_id ) {
			return new WP_Error(
				'power_coworker_missing_agent',
				__( 'An agent_id is required to create a session.', 'power-coworker' ),
				array( 'status' => 400 )
			);
		}

		$agent = $this->guard_site_agent(
			AgentsLib::instance()->agents()->get( $agent_id )
		);
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}

		$body = $this->stamp_client_metadata( $body );
		if ( is_wp_error( $body ) ) {
			return $body;
		}

		$body = $this->filter_session_fields( $body, self::ALLOWED_CREATE_FIELDS );

		// Stamp provenance server-side so the session is attributed to this plugin
		// regardless of what the browser sends.
		return $this->respond(
			AgentsLib::instance()->sessions()->create( $body, self::CREATED_BY )
		);
	}

	/**
	 * POST /sessions/browser-token — mint a browser session token bound to an
	 * agent, so the app can call the events API directly against the gateway.
	 *
	 * The token carries only the `session_events` scope (write), scoped to the
	 * given agent's sessions. The site service token used to mint it never leaves
	 * the server. Two precondition failures return actionable errors the user can
	 * fix — a non-HTTPS origin outside local dev (enable SSL) and an unregistered
	 * site (reconnect, with a link) — while any other failure returns a generic
	 * error (the specific cause is logged, see log_mint_failure()).
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function mint_browser_token( WP_REST_Request $request ) {
		$params   = $request->get_json_params();
		$agent_id = '';
		// is_string, not just isset: casting an array raises a warning and
		// yields the literal 'Array' (see create_session()).
		if ( is_array( $params ) && isset( $params['agent_id'] ) && is_string( $params['agent_id'] ) ) {
			$agent_id = $params['agent_id'];
		}
		if ( '' === $agent_id ) {
			return new WP_Error(
				'power_coworker_missing_agent',
				__( 'An agent_id is required to mint a browser session.', 'power-coworker' ),
				array( 'status' => 400 )
			);
		}

		$agent = $this->guard_site_agent(
			AgentsLib::instance()->agents()->get( $agent_id )
		);
		if ( is_wp_error( $agent ) ) {
			return $agent;
		}

		$origin = $this->request_site_origin( $request );
		if ( ! $this->origin_scheme_allowed( $origin ) ) {
			$this->log_mint_failure( 'origin not https: ' . $origin );
			return new WP_Error(
				'power_coworker_insecure_origin',
				__( 'Browser sessions require this site to be served over HTTPS. Enable SSL for this site to use the chat.', 'power-coworker' ),
				array( 'status' => 400 )
			);
		}

		// The user id is derived from auth-core's HMAC. A WP_Error here means the
		// site's HMAC secret is missing/malformed — i.e. it is not fully connected
		// to WP Engine AI — so fail with an actionable message + reconnect link
		// rather than leaking the raw user id to the gateway.
		$user = $this->browser_user_id();
		if ( is_wp_error( $user ) ) {
			$this->log_mint_failure( 'derive_user_id: ' . $user->get_error_code() . ': ' . $user->get_error_message() );
			return new WP_Error(
				'power_coworker_site_not_registered',
				__( 'This site is not fully connected to WP Engine AI. Reconnect the site to use the chat.', 'power-coworker' ),
				array(
					'status'        => 409,
					'reconnect_url' => $this->reconnect_url(),
				)
			);
		}

		// The user id and allowed origin are WP-specific and derived here; the
		// library builds the mint body (scope/ttl/rpm defaults) and calls the gateway.
		$result = AgentsLib::instance()->sessions()->mint_browser_session(
			array(
				'user'                    => $user,
				'agent_id'                => $agent_id,
				'allowed_origins'         => array( $origin ),
				'max_requests_per_minute' => self::BROWSER_TOKEN_RPM,
			),
			function_exists( 'wpe_auth_build_user_agent' )
				? wpe_auth_build_user_agent( 'power-coworker', POWER_COWORKER_VERSION )
				: 'power-coworker'
		);

		if ( is_wp_error( $result ) || empty( $result['token'] ) ) {
			if ( is_wp_error( $result ) ) {
				$this->log_mint_failure( $result->get_error_code() . ': ' . $result->get_error_message() );
			} else {
				$this->log_mint_failure( 'gateway response missing token' );
			}
			return new WP_Error(
				'power_coworker_mint_failed',
				__( 'Could not mint a browser session token.', 'power-coworker' ),
				array( 'status' => 502 )
			);
		}

		return new WP_REST_Response(
			array(
				'token'      => (string) $result['token'],
				'session_id' => isset( $result['session_id'] ) ? (string) $result['session_id'] : '',
				'expires_at' => isset( $result['expires_at'] ) ? (int) $result['expires_at'] : 0,
				'agent_id'   => isset( $result['agent_id'] ) ? (string) $result['agent_id'] : $agent_id,
			),
			200
		);
	}

	/**
	 * Record the real reason a browser token mint failed when WP_DEBUG is on.
	 *
	 * Most failure causes (missing HMAC secret, gateway rejection, etc.) return
	 * a generic error to the browser, so this keeps the specific cause available
	 * for local/support debugging without changing what the browser receives.
	 *
	 * @param string $reason Non-sensitive diagnostic detail.
	 *
	 * @return void
	 */
	private function log_mint_failure( string $reason ): void {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug-gated mint diagnostics for local troubleshooting.
		error_log( '[power-coworker] browser token mint failed: ' . $reason );
	}

	/**
	 * Admin URL where the user can reconnect this site to WP Engine AI.
	 *
	 * Points at the Power Hub settings page when Hub is present (it owns the
	 * site connection), else this plugin's own admin page. Mirrors the resolution
	 * in {@see AdminPage::bootstrap_data()} so the two stay consistent.
	 *
	 * @return string Escaped admin URL.
	 */
	private function reconnect_url(): string {
		$slug = \Power_Base::MENU_SLUG;

		return esc_url_raw( admin_url( 'admin.php?page=' . $slug ) );
	}

	/**
	 * DELETE /sessions/{session_id} — delete a session.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_session( WP_REST_Request $request ) {
		$session_id = (string) $request['session_id'];

		$existing = $this->guard_site_session(
			AgentsLib::instance()->sessions()->get( $session_id )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		return $this->respond( AgentsLib::instance()->sessions()->delete( $session_id ) );
	}

	/**
	 * PATCH /sessions/{session_id} — update a session (e.g. rename its title).
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_session( WP_REST_Request $request ) {
		$session_id = (string) $request['session_id'];
		$params     = $request->get_json_params();
		$body       = is_array( $params ) ? $params : array();

		$existing = $this->guard_site_session(
			AgentsLib::instance()->sessions()->get( $session_id )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		$body = $this->filter_session_fields( $body, self::ALLOWED_UPDATE_FIELDS );

		return $this->respond( AgentsLib::instance()->sessions()->update( $session_id, $body ) );
	}

	/**
	 * GET /sessions/{session_id}/events — poll the event stream.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function list_events( WP_REST_Request $request ) {
		$session_id = (string) $request['session_id'];

		$existing = $this->guard_site_session(
			AgentsLib::instance()->sessions()->get( $session_id )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		$query = array();
		foreach ( array( 'page', 'order', 'limit' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_string( $value ) && '' !== $value ) {
				$query[ $key ] = $value;
			}
		}

		return $this->respond( AgentsLib::instance()->sessions()->list_events( $session_id, $query ) );
	}

	/**
	 * POST /sessions/{session_id}/events — send user.message / user.tool_result.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function send_events( WP_REST_Request $request ) {
		$session_id = (string) $request['session_id'];
		$params     = $request->get_json_params();
		$body       = is_array( $params ) ? $params : array();

		$existing = $this->guard_site_session(
			AgentsLib::instance()->sessions()->get( $session_id )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		return $this->respond( AgentsLib::instance()->sessions()->send_events( $session_id, $body ) );
	}

	/**
	 * Resolve the opaque, gateway-facing user id for the current admin user.
	 *
	 * Uses auth-core's HMAC derivation so the raw WordPress user id never reaches
	 * the gateway. When the helper is unavailable (auth-core not loaded) we fall
	 * back to a namespaced raw id, since no derivation is possible. But when the
	 * helper IS available and derivation fails (e.g. the site's HMAC secret is
	 * missing/malformed because the site is not fully registered), we surface
	 * that WP_Error rather than leaking the raw id to the gateway.
	 *
	 * @return string|WP_Error Non-empty user id, or WP_Error when derivation fails.
	 */
	private function browser_user_id() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$wp_user_id = (string) get_current_user_id();
		if ( class_exists( \WPE\AI\Auth\Core::class ) && method_exists( \WPE\AI\Auth\Core::class, 'derive_user_id' ) ) {
			$derived = \WPE\AI\Auth\Core::derive_user_id( $wp_user_id );
			if ( is_wp_error( $derived ) ) {
				return $derived;
			}
			if ( is_string( $derived ) && '' !== $derived ) {
				return $derived;
			}
		}

		return 'wp-user-' . $wp_user_id;
	}

	/**
	 * Determine the origin to allow-list on the minted token: the browser's own
	 * origin when its host matches this site, else the site's canonical origin.
	 *
	 * The browser sends this exact origin on its cross-origin events fetches, so
	 * it must be a member of the token's allowed_origins.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return string Origin as scheme://host[:port].
	 */
	private function request_site_origin( WP_REST_Request $request ): string {
		$site_origin = $this->origin_of( site_url() );

		$header = (string) $request->get_header( 'origin' );
		if ( '' !== $header ) {
			$candidate = $this->origin_of( $header );
			$site_host = wp_parse_url( $site_origin, PHP_URL_HOST );
			$cand_host = wp_parse_url( $candidate, PHP_URL_HOST );
			if ( '' !== $candidate && $cand_host && $cand_host === $site_host ) {
				return $candidate;
			}
		}

		return $site_origin;
	}

	/**
	 * Pick allow-listed keys, preserving explicit nulls so a session PATCH can
	 * clear `reasoning_effort`.
	 *
	 * @param array<string, mixed> $body    Request body.
	 * @param string[]             $allowed Allowed keys.
	 *
	 * @return array<string, mixed>
	 */
	private function filter_session_fields( array $body, array $allowed ): array {
		$out = array();
		foreach ( $allowed as $key ) {
			if ( array_key_exists( $key, $body ) ) {
				$out[ $key ] = $body[ $key ];
			}
		}

		return $out;
	}

	/**
	 * Whether the given origin's scheme is permitted for browser session minting.
	 *
	 * Production requires HTTPS: the minted token authorises cross-origin calls
	 * straight to the gateway, so a plain-http origin would expose that token to
	 * network interception. Plain http is therefore permitted only on local
	 * installs (`wp_get_environment_type() === 'local'`), so contributors can run
	 * the chat against a non-SSL dev site (e.g. http://localhost). This mirrors
	 * the gateway's own BROWSER_TOKEN_ALLOW_HTTP_ORIGINS relaxation, which is
	 * likewise enabled only for local development.
	 *
	 * @param string $origin Origin as scheme://host[:port].
	 *
	 * @return bool True when the scheme is allowed in the current environment.
	 */
	private function origin_scheme_allowed( string $origin ): bool {
		if ( 0 === strpos( $origin, 'https://' ) ) {
			return true;
		}

		return 0 === strpos( $origin, 'http://' ) && 'local' === wp_get_environment_type();
	}

	/**
	 * Reduce a URL to its origin (scheme://host[:port]).
	 *
	 * @param string $url A URL.
	 *
	 * @return string The origin, or '' when the URL has no scheme/host.
	 */
	private function origin_of( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$origin = $parts['scheme'] . '://' . $parts['host'];
		if ( isset( $parts['port'] ) ) {
			$origin .= ':' . (int) $parts['port'];
		}

		return $origin;
	}
}
