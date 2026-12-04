<?php
/**
 * Shared base for the plugin's REST controllers.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Rest;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Response;
use WPE\AI\Agents\Plugin as AgentsLib;

/**
 * Common namespace, capability gate, and response mapping for every route.
 *
 * @since 0.1.0
 */
abstract class Controller {

	/**
	 * Cached Coworker agent ids for this site (per controller instance / request).
	 *
	 * @var string[]|null
	 */
	private $site_coworker_agent_ids_cache = null;

	/**
	 * REST namespace shared by every route in this plugin.
	 *
	 * @var string
	 */
	const REST_NAMESPACE = 'power/coworker/v1';

	/**
	 * Capability required for every route.
	 *
	 * @var string
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * App identifier stamped into the `metadata.created_by` of agents and sessions
	 * this plugin creates, and used to filter the list endpoints so the plugin
	 * only ever surfaces (and resets) its own records.
	 *
	 * @var string
	 */
	const CREATED_BY = 'power-coworker';

	/**
	 * Metadata key binding a WordPress-plugin agent to one auth client id (site).
	 *
	 * @var string
	 */
	const METADATA_CLIENT_KEY = 'wpe_plugin_client_id';

	/**
	 * Upper bound on agent list pages walked when collecting every agent this
	 * site owns.
	 *
	 * The gateway pages agent lists at 20 rows. Walk far enough that a site
	 * which has accumulated stray agents still finds its canonical one, but
	 * stay bounded so a paging bug cannot spin here. Mirrors `MAX_AGENT_PAGES`
	 * in the browser client (`src-app/coworkerAgent.js`).
	 *
	 * @var int
	 */
	const MAX_AGENT_PAGES = 10;

	/**
	 * The metadata filter that scopes agents/sessions list calls to the records
	 * this plugin created. Single-sourced here so the key and value cannot drift
	 * between the several call sites that must all filter identically.
	 *
	 * @return array<string, string>
	 */
	protected function created_by_filter(): array {
		return array( 'created_by' => self::CREATED_BY );
	}

	/**
	 * Resolve this site's auth client id for gateway metadata scoping.
	 *
	 * @return string Empty when the site is not registered.
	 */
	protected function site_client_id(): string {
		if ( function_exists( 'wpe_auth_get_client_id' ) ) {
			return (string) wpe_auth_get_client_id();
		}

		return (string) get_option( 'wpe_auth_client_id', '' );
	}

	/**
	 * Gateway list filter: agents belonging to this WordPress site only.
	 *
	 * @return array<string, string>|WP_Error Filter pair, or an error when unregistered.
	 */
	protected function client_id_filter() {
		$client_id = $this->site_client_id();
		if ( '' === $client_id ) {
			return new WP_Error(
				'power_coworker_missing_client_id',
				__( 'This site is not fully connected to WP Engine AI. Reconnect the site to use Power Coworker.', 'power-coworker' ),
				array( 'status' => 409 )
			);
		}

		return array( self::METADATA_CLIENT_KEY => $client_id );
	}

	/**
	 * Whether an agent record belongs to this WordPress site and plugin.
	 *
	 * @param array<string, mixed> $agent Agent record from the gateway.
	 *
	 * @return bool
	 */
	protected function agent_belongs_to_site( array $agent ): bool {
		$metadata = isset( $agent['metadata'] ) && is_array( $agent['metadata'] )
			? $agent['metadata']
			: array();

		$created_by = isset( $metadata['created_by'] ) ? (string) $metadata['created_by'] : '';
		if ( self::CREATED_BY !== $created_by ) {
			return false;
		}

		$client_id = $this->site_client_id();
		if ( '' === $client_id ) {
			return false;
		}

		return ( $metadata[ self::METADATA_CLIENT_KEY ] ?? '' ) === $client_id;
	}

	/**
	 * Filter a list response to WordPress-plugin agents for this site only.
	 *
	 * @param array<string, mixed> $response Decoded list response.
	 *
	 * @return array<string, mixed>
	 */
	protected function filter_site_agents( array $response ): array {
		$rows = isset( $response['data'] ) && is_array( $response['data'] )
			? $response['data']
			: array();

		$response['data'] = array_values(
			array_filter(
				$rows,
				function ( $row ) {
					return is_array( $row ) && $this->agent_belongs_to_site( $row );
				}
			)
		);

		return $response;
	}

	/**
	 * Extract the `data` rows from a list response.
	 *
	 * @param array<string, mixed> $response Decoded list response.
	 *
	 * @return array<int, mixed> The rows, or an empty array when absent.
	 */
	protected function list_rows( array $response ): array {
		return isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
	}

	/**
	 * Every agent record this site owns, following the gateway's pagination.
	 *
	 * Single-sourced so no caller re-implements the page walk. Stopping at page
	 * one would let a site with more than a page of stray agents miss its
	 * canonical Coworker agent, which downstream reads as "this site has no
	 * agent". Bounded by {@see self::MAX_AGENT_PAGES}.
	 *
	 * Returns the upstream error rather than a partial list when any page
	 * fails, so callers can distinguish "no agents" from "could not ask".
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	protected function site_agent_rows() {
		$scope = $this->client_id_filter();
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$agents = array();
		$cursor = '';

		for ( $page = 0; $page < self::MAX_AGENT_PAGES; $page++ ) {
			$result = $this->list_site_agent_page( $cursor, $scope );
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$agents = $this->collect_site_agent_rows( $agents, $result );

			$cursor = $this->next_agent_page_cursor( $result );
			if ( '' === $cursor ) {
				break;
			}
		}

		return $agents;
	}

	/**
	 * One page of agents for this site's client, optionally after a cursor.
	 *
	 * @param string               $cursor Pagination cursor, or empty for the first page.
	 * @param array<string, mixed> $scope  Client-id filter for the gateway list call.
	 * @return array<string, mixed>|WP_Error
	 */
	private function list_site_agent_page( string $cursor, array $scope ) {
		$query = ( '' === $cursor ) ? array() : array( 'next_page' => $cursor );
		return AgentsLib::instance()->agents()->list( $query, $scope );
	}

	/**
	 * Append this site's rows from one list response onto the accumulator.
	 *
	 * @param array<int, array<string, mixed>> $agents Accumulator.
	 * @param array<string, mixed>             $result Gateway list response.
	 * @return array<int, array<string, mixed>>
	 */
	private function collect_site_agent_rows( array $agents, array $result ): array {
		foreach ( $this->list_rows( $this->filter_site_agents( $result ) ) as $row ) {
			if ( is_array( $row ) ) {
				$agents[] = $row;
			}
		}
		return $agents;
	}

	/**
	 * Cursor for the next list page, or empty when this page was the last.
	 *
	 * @param array<string, mixed> $result Gateway list response.
	 * @return string
	 */
	private function next_agent_page_cursor( array $result ): string {
		return isset( $result['next_page'] ) && is_string( $result['next_page'] )
			? $result['next_page']
			: '';
	}

	/**
	 * Agent ids for this site's WordPress Coworker agents.
	 *
	 * Returns the upstream error rather than an empty array when the lookup
	 * fails: an empty list is load-bearing downstream (the browser reads "no
	 * sessions" as "every session was deleted" and drops its cached transcript),
	 * so a transient gateway failure must never be cached or reported as "none".
	 *
	 * @return string[]|WP_Error
	 */
	protected function site_coworker_agent_ids() {
		if ( null !== $this->site_coworker_agent_ids_cache ) {
			return $this->site_coworker_agent_ids_cache;
		}

		$rows = $this->site_agent_rows();
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}

		$ids = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['id'] ) && is_string( $row['id'] ) && '' !== $row['id'] ) {
				$ids[] = $row['id'];
			}
		}

		$this->site_coworker_agent_ids_cache = $ids;

		return $this->site_coworker_agent_ids_cache;
	}

	/**
	 * Resolve the agent id from a session list/detail record.
	 *
	 * @param array<string, mixed> $session Session record from the gateway.
	 *
	 * @return string
	 */
	protected function session_agent_id( array $session ): string {
		if ( isset( $session['agent_id'] ) && is_string( $session['agent_id'] ) && '' !== $session['agent_id'] ) {
			return $session['agent_id'];
		}

		if (
			isset( $session['agent'] )
			&& is_array( $session['agent'] )
			&& isset( $session['agent']['id'] )
			&& is_string( $session['agent']['id'] )
		) {
			return $session['agent']['id'];
		}

		return '';
	}

	/**
	 * Whether a session belongs to this site's WordPress Coworker agent.
	 *
	 * @param array<string, mixed> $session        Session record from the gateway.
	 * @param string[]             $site_agent_ids Optional preloaded Coworker agent ids.
	 *
	 * @return bool
	 */
	protected function session_belongs_to_site( array $session, array $site_agent_ids = array() ): bool {
		$metadata = isset( $session['metadata'] ) && is_array( $session['metadata'] )
			? $session['metadata']
			: array();

		$created_by = isset( $metadata['created_by'] ) ? (string) $metadata['created_by'] : '';
		if ( self::CREATED_BY !== $created_by ) {
			return false;
		}

		if ( array() === $site_agent_ids ) {
			$resolved       = $this->site_coworker_agent_ids();
			$site_agent_ids = is_wp_error( $resolved ) ? array() : $resolved;
		}

		if ( array() === $site_agent_ids ) {
			return false;
		}

		$agent_id = $this->session_agent_id( $session );
		if ( '' === $agent_id || ! in_array( $agent_id, $site_agent_ids, true ) ) {
			return false;
		}

		$client_id = $this->site_client_id();
		if ( '' === $client_id ) {
			return false;
		}

		$stored = isset( $metadata[ self::METADATA_CLIENT_KEY ] )
			? (string) $metadata[ self::METADATA_CLIENT_KEY ]
			: '';

		// New sessions are stamped with this site's client id at create time.
		if ( '' !== $stored ) {
			return $stored === $client_id;
		}

		// Legacy sessions predate client_id stamping — agent ownership is the scope.
		return true;
	}

	/**
	 * Decide session ownership from the record alone, without an agent lookup.
	 *
	 * Sessions this plugin creates are stamped server-side with the site's client
	 * id ({@see stamp_client_metadata}, which discards any browser-supplied
	 * value), so that stamp is sufficient on its own. Sessions created before
	 * stamping existed carry no stamp and cannot be decided here.
	 *
	 * @param array<string, mixed> $session Session record from the gateway.
	 *
	 * @return bool|null True/false when decidable, null for an unstamped legacy
	 *                   session that still needs the agent-ownership fallback.
	 */
	protected function session_stamp_match( array $session ): ?bool {
		$metadata = isset( $session['metadata'] ) && is_array( $session['metadata'] )
			? $session['metadata']
			: array();

		$created_by = isset( $metadata['created_by'] ) ? (string) $metadata['created_by'] : '';
		if ( self::CREATED_BY !== $created_by ) {
			return false;
		}

		$client_id = $this->site_client_id();
		if ( '' === $client_id ) {
			return false;
		}

		$stored = isset( $metadata[ self::METADATA_CLIENT_KEY ] )
			? (string) $metadata[ self::METADATA_CLIENT_KEY ]
			: '';

		if ( '' === $stored ) {
			return null;
		}

		return $stored === $client_id;
	}

	/**
	 * Filter a session list response to this site's Coworker agent only.
	 *
	 * @param array<string, mixed> $response       Decoded list response.
	 * @param string[]             $site_agent_ids Preloaded Coworker agent ids.
	 *
	 * @return array<string, mixed>
	 */
	protected function filter_site_sessions( array $response, array $site_agent_ids ): array {
		$rows = isset( $response['data'] ) && is_array( $response['data'] )
			? $response['data']
			: array();

		$response['data'] = array_values(
			array_filter(
				$rows,
				function ( $row ) use ( $site_agent_ids ) {
					return is_array( $row ) && $this->session_belongs_to_site( $row, $site_agent_ids );
				}
			)
		);

		return $response;
	}

	/**
	 * Verify a fetched session belongs to this site before returning or mutating it.
	 *
	 * @param array<string, mixed>|WP_Error $result Session record or error.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	protected function guard_site_session( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// Fast path: the client-id stamp settles ownership from the record we
		// already fetched. This matters because the browser polls
		// GET /sessions/{id}/events about once a second on the WP-proxy
		// fallback, and the agent lookup below is a second gateway round-trip
		// that the per-request cache cannot amortise across polls.
		$stamped = $this->session_stamp_match( $result );
		if ( null !== $stamped ) {
			return $stamped ? $result : $this->session_not_found();
		}

		// Unstamped legacy session: fall back to agent ownership.
		$site_agent_ids = $this->site_coworker_agent_ids();
		if ( is_wp_error( $site_agent_ids ) ) {
			return $site_agent_ids;
		}

		if ( ! $this->session_belongs_to_site( $result, $site_agent_ids ) ) {
			return $this->session_not_found();
		}

		return $result;
	}

	/**
	 * The 404 returned for a session this site does not own.
	 *
	 * Deliberately indistinguishable from a genuinely missing session, so the
	 * route cannot be used to probe for session ids on other sites.
	 *
	 * @return WP_Error
	 */
	protected function session_not_found(): WP_Error {
		return new WP_Error(
			'power_coworker_session_not_found',
			__( 'Session not found.', 'power-coworker' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Verify a fetched agent belongs to this site before returning or mutating it.
	 *
	 * @param array<string, mixed>|WP_Error $result Agent record or error.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	protected function guard_site_agent( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! $this->agent_belongs_to_site( $result ) ) {
			return new WP_Error(
				'power_coworker_agent_not_found',
				__( 'Agent not found.', 'power-coworker' ),
				array( 'status' => 404 )
			);
		}

		return $result;
	}

	/**
	 * Stamp server-owned metadata (this site's client id + provenance scrub) on
	 * an agent or session create/claim payload. Shared by both so the scrub of
	 * browser-supplied `created_by` / client-id values can never drift between
	 * the two paths.
	 *
	 * @param array<string, mixed> $fields Agent or session fields from the request.
	 *
	 * @return array<string, mixed>|WP_Error
	 */
	protected function stamp_client_metadata( array $fields ) {
		$client_id = $this->site_client_id();
		if ( '' === $client_id ) {
			return new WP_Error(
				'power_coworker_missing_client_id',
				__( 'This site is not fully connected to WP Engine AI. Reconnect the site to use Power Coworker.', 'power-coworker' ),
				array( 'status' => 409 )
			);
		}

		$metadata = isset( $fields['metadata'] ) && is_array( $fields['metadata'] )
			? $fields['metadata']
			: array();

		unset( $metadata[ self::METADATA_CLIENT_KEY ], $metadata['created_by'] );
		$metadata[ self::METADATA_CLIENT_KEY ] = $client_id;

		$fields['metadata'] = $metadata;

		return $fields;
	}

	/**
	 * Register this controller's routes.
	 *
	 * @return void
	 */
	abstract public function register(): void;

	/**
	 * Capability gate for every route. WordPress verifies the REST nonce for
	 * cookie-authenticated admin requests separately.
	 *
	 * @return bool
	 */
	public function check_permission(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * Map an agents-library result (decoded body array, or {@see WP_Error}) to a
	 * REST response. A `WP_Error` is returned as-is so WordPress renders it with
	 * the status carried in its error data (e.g. the gateway's HTTP status);
	 * a body array is returned as a 200.
	 *
	 * @param array<string, mixed>|WP_Error $result Library result.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	protected function respond( $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}
}
