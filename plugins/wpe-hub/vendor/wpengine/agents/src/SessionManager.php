<?php
/**
 * High-level facade for agent sessions, their events, and browser session tokens.
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps {@see RestClient} with the session/event/browser-token surface of the AI
 * Gateway. All methods return a decoded response array on success or a
 * {@see WP_Error} on failure; callers must check with `is_wp_error()`.
 *
 * Like {@see AgentManager}, this facade performs no capability or authentication
 * checks: it acts with the site's service credentials (via wpe-auth-core) and is
 * callable from any server-side context. Enforcing *who* may invoke it — and
 * deriving WP-specific inputs such as the user id and request origin passed to
 * {@see self::mint_browser_session()} — is the caller's responsibility at its own
 * trust boundary (PHP-22).
 *
 * @since 0.2.0
 */
class SessionManager {

	use RequiresProjectId;

	/**
	 * Requested lifetime (seconds) for a minted browser token. The gateway caps
	 * this at 10 minutes; callers refresh before expiry.
	 *
	 * @var int
	 */
	const BROWSER_TOKEN_TTL = 600;

	/**
	 * Default per-minute request cap requested for a minted browser token when the
	 * caller passes no `max_requests_per_minute`. Kept conservative; a consumer
	 * that polls harder should request a higher value explicitly. The gateway
	 * clamps the request to its own ceiling (currently 120 RPM).
	 *
	 * @var int
	 */
	const BROWSER_TOKEN_MAX_RPM = 30;

	/**
	 * Loop guard for {@see self::delete_all()} — an upper bound on list/delete
	 * passes so a persistently failing delete can never spin forever.
	 *
	 * @var int
	 */
	const DELETE_ALL_MAX_PASSES = 500;

	/**
	 * Transport client.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param RestClient|null $client Optional transport client. Defaults to a new instance.
	 */
	public function __construct( ?RestClient $client = null ) {
		$this->client = $client ?? new RestClient();
	}

	/**
	 * Create a session.
	 *
	 * @param array<string, mixed> $fields     Session fields (e.g. `{ agent: { id }, title }`).
	 * @param string               $created_by Optional identifier for the app creating
	 *                                          the session, stamped into
	 *                                          `metadata.created_by` for provenance. When
	 *                                          non-empty it is authoritative and overrides
	 *                                          any `created_by` already in `$fields['metadata']`;
	 *                                          other metadata keys are preserved. Empty (the
	 *                                          default) leaves `$fields` untouched.
	 *
	 * @return array<string, mixed>|WP_Error Decoded session on success, WP_Error on failure.
	 */
	public function create( array $fields, string $created_by = '' ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( '' !== $created_by ) {
			$metadata = ( isset( $fields['metadata'] ) && is_array( $fields['metadata'] ) )
				? $fields['metadata']
				: array();

			$metadata['created_by'] = $created_by;
			$fields['metadata']     = $metadata;
		}

		return $this->client->create_session( $fields );
	}

	/**
	 * List the sessions under the caller's project.
	 *
	 * @param array<string, scalar> $query    Optional query parameters (e.g. `page`, `agent_id`, `project_id`).
	 * @param array<string, scalar> $metadata Optional single metadata key => value
	 *                                         exact-match filter (e.g. filter to a
	 *                                         `created_by`); merged into the query.
	 *
	 * @return array<string, mixed>|WP_Error Decoded list envelope on success, WP_Error on failure.
	 */
	public function list( array $query = array(), array $metadata = array() ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$query = $this->with_required_project_id( $query );
		if ( $query instanceof WP_Error ) {
			return $query;
		}

		return $this->client->list_sessions( array_merge( $query, RestClient::metadata_filter( $metadata ) ) );
	}

	/**
	 * Fetch a single session by ID.
	 *
	 * @param string $session_id Session ID.
	 *
	 * @return array<string, mixed>|WP_Error Decoded session on success, WP_Error on failure.
	 */
	public function get( string $session_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$error = $this->require_id( $session_id );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $this->client->get_session( $session_id );
	}

	/**
	 * Partially update a session (e.g. rename its title).
	 *
	 * @param string               $session_id Session ID.
	 * @param array<string, mixed> $fields     Fields to update.
	 *
	 * @return array<string, mixed>|WP_Error Decoded session on success, WP_Error on failure.
	 */
	public function update( string $session_id, array $fields ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$error = $this->require_id( $session_id );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $this->client->update_session( $session_id, $fields );
	}

	/**
	 * Delete a session.
	 *
	 * @param string $session_id Session ID.
	 *
	 * @return array<string, mixed>|WP_Error Empty array on success, WP_Error on failure.
	 */
	public function delete( string $session_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$error = $this->require_id( $session_id );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $this->client->delete_session( $session_id );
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
		$error = $this->require_id( $session_id );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $this->client->list_events( $session_id, $query );
	}

	/**
	 * Post events to a session (e.g. `user.message`, `user.tool_result`).
	 *
	 * @param string               $session_id Session ID.
	 * @param array<string, mixed> $body       Events body (e.g. `{ events: [...] }`).
	 *
	 * @return array<string, mixed>|WP_Error Decoded response on success, WP_Error on failure.
	 */
	public function send_events( string $session_id, array $body ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$error = $this->require_id( $session_id );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $this->client->send_events( $session_id, $body );
	}

	/**
	 * Delete the sessions owned by the site, optionally scoped to a metadata
	 * filter.
	 *
	 * Re-fetches the first page each pass and deletes until the list is empty,
	 * which avoids pagination-cursor drift as items are removed. Bounded by
	 * {@see self::DELETE_ALL_MAX_PASSES}. With no filter every session is
	 * deleted; pass a single metadata key => value (e.g. `created_by`) to delete
	 * only the sessions a given app created and leave others untouched.
	 *
	 * @param array<string, scalar> $metadata Optional single metadata key => value
	 *                                         exact-match filter.
	 *
	 * @return int The number of sessions deleted.
	 */
	public function delete_all( array $metadata = array() ): int {
		$deleted = 0;
		$query   = $this->with_required_project_id( array() );

		if ( $query instanceof WP_Error ) {
			return $deleted;
		}

		$query = array_merge( $query, RestClient::metadata_filter( $metadata ) );

		for ( $pass = 0; $pass < self::DELETE_ALL_MAX_PASSES; $pass++ ) {
			$result = $this->client->list_sessions( $query );
			if ( is_wp_error( $result ) ) {
				break;
			}

			$list = ( isset( $result['data'] ) && is_array( $result['data'] ) ) ? $result['data'] : array();
			if ( array() === $list ) {
				break;
			}

			$progress = $this->delete_session_page( $list );
			$deleted += $progress;

			// The list was non-empty but nothing was deleted this pass (every
			// delete failed, or every row lacked an id). Re-fetching would return
			// the same page, so stop rather than spin to the guard limit.
			if ( 0 === $progress ) {
				break;
			}
		}

		return $deleted;
	}

	/**
	 * Delete every identifiable session in one listing page.
	 *
	 * @param array<int, mixed> $sessions Session rows from a list response.
	 *
	 * @return int The number of sessions successfully deleted in this page.
	 */
	private function delete_session_page( array $sessions ): int {
		$deleted = 0;

		foreach ( $sessions as $session ) {
			$id = ( is_array( $session ) && isset( $session['id'] ) ) ? (string) $session['id'] : '';
			if ( '' === $id ) {
				continue;
			}
			if ( ! is_wp_error( $this->client->delete_session( $id ) ) ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Mint a browser session token bound to an agent.
	 *
	 * `user`, `agent_id`, and a non-empty `allowed_origins` are required (the
	 * caller derives these from its own WP context). `permissions`, `expires_at`,
	 * and `max_requests_per_minute` default to the `session_events` write scope,
	 * {@see self::BROWSER_TOKEN_TTL}, and {@see self::BROWSER_TOKEN_MAX_RPM} unless
	 * overridden.
	 *
	 * @param array<string, mixed> $args      Mint inputs: `user`, `agent_id`, `allowed_origins` (required); optional `permissions`, `expires_at`, `max_requests_per_minute`, `is_anonymous`.
	 * @param string               $caller_ua Optional UA-formatted identifier for the server-side caller (e.g. "wpe-ai-chatbot/0.2.0 wp/6.7").
	 *
	 * @return array<string, mixed>|WP_Error Decoded mint response ({ token, session_id, expires_at, agent_id }) on success, WP_Error on failure.
	 */
	public function mint_browser_session( array $args, string $caller_ua = '' ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$user     = isset( $args['user'] ) ? (string) $args['user'] : '';
		$agent_id = isset( $args['agent_id'] ) ? (string) $args['agent_id'] : '';
		$origins  = ( isset( $args['allowed_origins'] ) && is_array( $args['allowed_origins'] ) )
			? array_values(
				array_filter(
					array_map(
						static function ( $origin ) {
							return trim( (string) $origin );
						},
						$args['allowed_origins']
					)
				)
			)
			: array();

		if ( '' === trim( $user ) ) {
			return new WP_Error( 'wpe_agents_missing_user', __( 'A user identifier is required to mint a browser session.', 'wpe-agents' ) );
		}

		if ( '' === trim( $agent_id ) ) {
			return new WP_Error( 'wpe_agents_missing_agent', __( 'An agent_id is required to mint a browser session.', 'wpe-agents' ) );
		}

		if ( array() === $origins ) {
			return new WP_Error( 'wpe_agents_missing_origins', __( 'At least one allowed origin is required to mint a browser session.', 'wpe-agents' ) );
		}

		$permissions = ( isset( $args['permissions'] ) && is_array( $args['permissions'] ) )
			? $args['permissions']
			: array( 'session_events' => 'write' );

		$expires_at = isset( $args['expires_at'] )
			? (int) $args['expires_at']
			: time() + self::BROWSER_TOKEN_TTL;

		$max_rpm = isset( $args['max_requests_per_minute'] )
			? (int) $args['max_requests_per_minute']
			: self::BROWSER_TOKEN_MAX_RPM;

		$body = array(
			'user'                    => $user,
			'permissions'             => $permissions,
			'agent_id'                => $agent_id,
			'allowed_origins'         => $origins,
			'expires_at'              => $expires_at,
			'max_requests_per_minute' => $max_rpm,
		);

		if ( '' !== $caller_ua ) {
			$body['caller_ua'] = $caller_ua;
		}

		if ( isset( $args['is_anonymous'] ) ) {
			$body['is_anonymous'] = (bool) $args['is_anonymous'];
		}

		return $this->client->mint_browser_session( $body );
	}

	/**
	 * Revoke all active browser sessions for one opaque user within this site.
	 *
	 * @param string $user_id Opaque, site-scoped user identifier.
	 *
	 * @return array<string, mixed>|WP_Error Empty array on success, WP_Error on failure.
	 */
	public function revoke_browser_sessions_by_user( string $user_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( '' === trim( $user_id ) ) {
			return new WP_Error( 'wpe_agents_missing_user', __( 'A user identifier is required to revoke browser sessions.', 'wpe-agents' ) );
		}

		return $this->client->revoke_browser_sessions_by_user( $user_id );
	}

	/**
	 * Validate a non-empty session ID.
	 *
	 * @param string $session_id Session ID.
	 *
	 * @return WP_Error|null WP_Error when empty, null when valid.
	 */
	private function require_id( string $session_id ): ?WP_Error {
		if ( '' === trim( $session_id ) ) {
			return new WP_Error( 'wpe_agents_missing_session_id', __( 'A session ID is required.', 'wpe-agents' ) );
		}

		return null;
	}
}
