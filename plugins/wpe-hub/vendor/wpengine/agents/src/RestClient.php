<?php
/**
 * Thin REST client for the managed Agents API (`/v1/agents`).
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Wraps the gateway's Agent endpoints.
 *
 * All transport, bearer-token management, the `WPEngine-Project` header, and
 * 401/403 refresh are delegated to wpe-auth-core's `wpe_auth_api_request()`.
 * This client only builds request shapes and maps responses to either a decoded
 * body array or a {@see WP_Error}. It never logs request/response bodies or
 * tokens (PHP-38).
 *
 * Higher-level payload building (required-field validation, grounding
 * normalisation) lives in {@see AgentManager}; this client passes whatever
 * payload it is handed straight through to the gateway.
 *
 * @since 0.1.0
 */
class RestClient {

	/**
	 * Default request timeout in seconds.
	 *
	 * @var int
	 */
	const TIMEOUT_DEFAULT = 15;

	/**
	 * Timeout (seconds) for session and browser-session-token operations, which
	 * do a little more gateway-side work (agent-ownership checks, inserts) than a
	 * plain read.
	 *
	 * @var int
	 */
	const TIMEOUT_SESSION = 30;

	/**
	 * Short timeout for best-effort browser-session revocation during logout.
	 *
	 * @var int
	 */
	const TIMEOUT_REVOCATION = 5;

	/**
	 * Longer timeout (seconds) for posting session events, since sending an event
	 * enqueues an agent run that the gateway may process before responding.
	 *
	 * @var int
	 */
	const TIMEOUT_EVENTS = 120;

	/**
	 * Optional User-Agent override. Null builds one from the library slug/version.
	 *
	 * @var RestClientTransport
	 */
	private $transport;

	/**
	 * Constructor.
	 *
	 * @param string|null $gateway_url Optional gateway base URL. Defaults to WpeAuthCore::gateway_url().
	 * @param string|null $user_agent  Optional User-Agent string.
	 */
	public function __construct( ?string $gateway_url = null, ?string $user_agent = null ) {
		$this->transport = new RestClientTransport( $gateway_url, $user_agent );
	}

	/**
	 * Create an agent.
	 *
	 * @param array<string, mixed> $payload Agent create payload (see AgentManager::create()).
	 *
	 * @return array<string, mixed>|WP_Error Decoded agent on success, WP_Error on failure.
	 */
	public function create_agent( array $payload ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'POST', '/v1/agents', $payload, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Fetch a single agent by ID.
	 *
	 * @param string $agent_id Agent ID.
	 *
	 * @return array<string, mixed>|WP_Error Decoded agent on success, WP_Error on failure.
	 */
	public function get_agent( string $agent_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'GET', '/v1/agents/' . rawurlencode( $agent_id ), null, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Build the gateway's exact-match metadata filter query params from a single
	 * key => value pair. The agents and sessions list endpoints accept one
	 * `metadata_key`/`metadata_value` pair; extra pairs are ignored. An empty
	 * filter (or an empty key) yields no params.
	 *
	 * @param array<string, mixed> $metadata Single metadata key => value filter.
	 *                                       Values may be non-scalar (untrusted
	 *                                       REST input); the guard below skips
	 *                                       those.
	 *
	 * @return array<string, string> Gateway query params (empty when no filter).
	 */
	public static function metadata_filter( array $metadata ): array {
		foreach ( $metadata as $key => $value ) {
			// Skip empty keys and non-scalar values (the latter would trip a PHP
			// "Array to string conversion" warning on the cast below).
			if ( '' === (string) $key || ! is_scalar( $value ) ) {
				continue;
			}
			return array(
				'metadata_key'   => (string) $key,
				'metadata_value' => (string) $value,
			);
		}

		return array();
	}

	/**
	 * List the agents visible to the authenticated caller's site.
	 *
	 * @param array<string, scalar> $query Optional query parameters (e.g. `next_page`).
	 *
	 * @return array<string, mixed>|WP_Error Decoded list envelope on success, WP_Error on failure.
	 */
	public function list_agents( array $query = array() ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$path = '/v1/agents';

		if ( array() !== $query ) {
			$path .= '?' . http_build_query( $query );
		}

		return $this->request( 'GET', $path, null, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Partially update an agent.
	 *
	 * Maps to `PATCH /v1/agents/{agent_id}`: omitted keys preserve the stored
	 * value, an explicit null clears the field (per the gateway's per-field
	 * rules), and a value replaces it.
	 *
	 * @param string               $agent_id Agent ID.
	 * @param array<string, mixed> $fields   Fields to update.
	 *
	 * @return array<string, mixed>|WP_Error Decoded agent on success, WP_Error on failure.
	 */
	public function update_agent( string $agent_id, array $fields ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request(
			'PATCH',
			'/v1/agents/' . rawurlencode( $agent_id ),
			$fields,
			self::TIMEOUT_DEFAULT
		);
	}

	/**
	 * Delete an agent.
	 *
	 * @param string $agent_id Agent ID.
	 *
	 * @return array<string, mixed>|WP_Error Empty array on success, WP_Error on failure.
	 */
	public function delete_agent( string $agent_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'DELETE', '/v1/agents/' . rawurlencode( $agent_id ), null, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Create a session.
	 *
	 * @param array<string, mixed> $body Session create body (e.g. `{ agent: { id }, title }`).
	 *
	 * @return array<string, mixed>|WP_Error Decoded session on success, WP_Error on failure.
	 */
	public function create_session( array $body ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'POST', '/v1/sessions', $body, self::TIMEOUT_SESSION );
	}

	/**
	 * List the sessions visible to the authenticated caller's site.
	 *
	 * @param array<string, scalar> $query Optional query parameters (e.g. `page`).
	 *
	 * @return array<string, mixed>|WP_Error Decoded list envelope on success, WP_Error on failure.
	 */
	public function list_sessions( array $query = array() ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$path = '/v1/sessions';

		if ( array() !== $query ) {
			$path .= '?' . http_build_query( $query );
		}

		return $this->request( 'GET', $path, null, self::TIMEOUT_SESSION );
	}

	/**
	 * Fetch a single session by ID.
	 *
	 * @param string $session_id Session ID.
	 *
	 * @return array<string, mixed>|WP_Error Decoded session on success, WP_Error on failure.
	 */
	public function get_session( string $session_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'GET', '/v1/sessions/' . rawurlencode( $session_id ), null, self::TIMEOUT_SESSION );
	}

	/**
	 * Partially update a session (e.g. rename its title).
	 *
	 * @param string               $session_id Session ID.
	 * @param array<string, mixed> $fields     Fields to update.
	 *
	 * @return array<string, mixed>|WP_Error Decoded session on success, WP_Error on failure.
	 */
	public function update_session( string $session_id, array $fields ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'PATCH', '/v1/sessions/' . rawurlencode( $session_id ), $fields, self::TIMEOUT_SESSION );
	}

	/**
	 * Delete a session.
	 *
	 * @param string $session_id Session ID.
	 *
	 * @return array<string, mixed>|WP_Error Empty array on success, WP_Error on failure.
	 */
	public function delete_session( string $session_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'DELETE', '/v1/sessions/' . rawurlencode( $session_id ), null, self::TIMEOUT_SESSION );
	}

	/**
	 * List a session's events.
	 *
	 * @param string                $session_id Session ID.
	 * @param array<string, scalar> $query      Optional query parameters (`page`, `order`, `limit`).
	 *
	 * @return array<string, mixed>|WP_Error Decoded events envelope on success, WP_Error on failure.
	 */
	public function list_events( string $session_id, array $query = array() ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$path = '/v1/sessions/' . rawurlencode( $session_id ) . '/events';

		if ( array() !== $query ) {
			$path .= '?' . http_build_query( $query );
		}

		return $this->request( 'GET', $path, null, self::TIMEOUT_SESSION );
	}

	/**
	 * Post events to a session (e.g. `user.message`, `user.tool_result`).
	 *
	 * Uses the longer {@see self::TIMEOUT_EVENTS} because posting an event can
	 * trigger an agent run the gateway processes before responding.
	 *
	 * @param string               $session_id Session ID.
	 * @param array<string, mixed> $body       Events body (e.g. `{ events: [...] }`).
	 *
	 * @return array<string, mixed>|WP_Error Decoded response on success, WP_Error on failure.
	 */
	public function send_events( string $session_id, array $body ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request(
			'POST',
			'/v1/sessions/' . rawurlencode( $session_id ) . '/events',
			$body,
			self::TIMEOUT_EVENTS
		);
	}

	/**
	 * Mint a browser session token.
	 *
	 * @param array<string, mixed> $body Mint body (user, permissions, agent_id, allowed_origins, expires_at, max_requests_per_minute).
	 *
	 * @return array<string, mixed>|WP_Error Decoded mint response ({ token, session_id, ... }) on success, WP_Error on failure.
	 */
	public function mint_browser_session( array $body ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'POST', '/v1/browser/client_secret', $body, self::TIMEOUT_SESSION );
	}

	/**
	 * Revoke all active browser sessions for one opaque user within the site.
	 *
	 * @param string $user_id Opaque, site-scoped user identifier.
	 *
	 * @return array<string, mixed>|WP_Error Empty array on success, WP_Error on failure.
	 */
	public function revoke_browser_sessions_by_user( string $user_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request(
			'DELETE',
			'/v1/browser/client_secret',
			array( 'user' => $user_id ),
			self::TIMEOUT_REVOCATION
		);
	}

	/**
	 * List the models available to the caller.
	 *
	 * @return array<string, mixed>|WP_Error Decoded models envelope on success, WP_Error on failure.
	 */
	public function list_models() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'GET', '/v1/models', null, self::TIMEOUT_DEFAULT );
	}

	/**
	 * List the knowledge base collections available to the caller.
	 *
	 * @return array<string, mixed>|WP_Error Decoded collections envelope on success, WP_Error on failure.
	 */
	public function list_collections() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'GET', '/v1/kb/collections', null, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Fetch a registered site by its stable site ID or OAuth client ID.
	 *
	 * The gateway accepts either identifier at this path (dual REST addressing).
	 *
	 * @param string $site_identifier Stable site ID or OAuth client ID.
	 *
	 * @return array<string, mixed>|WP_Error Decoded site record on success, WP_Error on failure.
	 */
	public function get_site( string $site_identifier ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'GET', '/v1/sites/' . rawurlencode( $site_identifier ), null, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Build and dispatch an authenticated request, mapping the response.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $path    Path beneath the gateway base URL.
	 * @param array<string, mixed>|null $body    Optional JSON body.
	 * @param int                       $timeout Request timeout in seconds.
	 *
	 * @return array<string, mixed>|WP_Error Decoded body on 2xx, WP_Error otherwise.
	 */
	private function request( string $method, string $path, ?array $body, int $timeout ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->transport->request( $method, $path, $body, $timeout );
	}
}
