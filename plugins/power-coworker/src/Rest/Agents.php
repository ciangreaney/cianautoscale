<?php
/**
 * Agent CRUD + health routes.
 *
 * CRUD delegates to the shared agents library (site service token). The health
 * action cross-checks each agent's knowledge_base collections and model against
 * the live catalog so operators can spot agents pointing at deleted collections
 * or unavailable models.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Rest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WPE\AI\Agents\Plugin as AgentsLib;
use WPE\AI\Coworker\KbIndexing;
use WPE\AI\Coworker\PopoutAvailability;

/**
 * REST controller for managing agents and reporting their health.
 *
 * @since 0.1.0
 */
class Agents extends Controller {

	/**
	 * Fields forwarded to the gateway on create/update. Everything else in the
	 * request body is ignored so the browser cannot set arbitrary agent fields.
	 *
	 * @var string[]
	 */
	const ALLOWED_FIELDS = array(
		'name',
		'model',
		'description',
		'system_prompt',
		'temperature',
		'max_tokens',
		'reasoning_effort',
		'tools',
		'metadata',
		'project_id',
	);

	/**
	 * Upper bound on session list/delete passes per agent during a debug reset,
	 * guarding against a gateway that keeps returning rows we cannot delete.
	 *
	 * @var int
	 */
	const RESET_MAX_PASSES = 20;

	/**
	 * Coworker template ids accepted as the canonical site agent (mirrors JS).
	 *
	 * @var string[]
	 */
	private const COWORKER_TEMPLATE_IDS = array(
		'power-coworker',
		'wordpress-assistant',
	);

	/**
	 * Register agent routes.
	 *
	 * @return void
	 */
	public function register(): void {
		$permission = array( $this, 'check_permission' );

		register_rest_route(
			self::REST_NAMESPACE,
			'/agents',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'list_agents' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'create_agent' ),
					'permission_callback' => $permission,
				),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/agents/health',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'health' ),
				'permission_callback' => $permission,
			)
		);

		// Debug-only: wipe all agents (and their sessions) for the site. Mirrors
		// the kb-settings WPE_HUB_DEBUG gate; the route simply doesn't exist
		// otherwise, so it fails closed.
		if ( defined( 'WPE_HUB_DEBUG' ) && WPE_HUB_DEBUG ) {
			register_rest_route(
				self::REST_NAMESPACE,
				'/debug/reset-agents',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'reset_agents' ),
					'permission_callback' => $permission,
				)
			);
		}

		register_rest_route(
			self::REST_NAMESPACE,
			'/agents/(?P<agent_id>[A-Za-z0-9_-]+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_agent' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'update_agent' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_agent' ),
					'permission_callback' => $permission,
				),
			)
		);
	}

	/**
	 * GET /agents — list agents owned by the site.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function list_agents( WP_REST_Request $request ) {
		$query  = array();
		$cursor = $request->get_param( 'next_page' );
		if ( is_string( $cursor ) && '' !== $cursor ) {
			$query['next_page'] = $cursor;
		}

		$scope = $this->client_id_filter();
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$result = AgentsLib::instance()->agents()->list( $query, $scope );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$filtered = $this->filter_site_agents( $result );
		$this->remember_canonical_in_rows( $this->list_rows( $filtered ) );

		return $this->respond( $filtered );
	}

	/**
	 * POST /agents — create an agent.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function create_agent( WP_REST_Request $request ) {
		$fields = $this->collect_fields( $request );
		$fields = $this->stamp_client_metadata( $fields );
		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		$result = AgentsLib::instance()->agents()->create( $fields, self::CREATED_BY );
		if ( ! is_wp_error( $result ) ) {
			KbIndexing::instance()->sync_from_agent_fields( $fields );
			$this->sync_popout_availability( $result, $fields );
		}

		return $this->respond( $result );
	}

	/**
	 * GET /agents/{agent_id} — fetch a single agent.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function get_agent( WP_REST_Request $request ) {
		$agent_id = (string) $request['agent_id'];
		$result   = $this->guard_site_agent(
			AgentsLib::instance()->agents()->get( $agent_id )
		);
		if ( $this->is_not_found_error( $result ) ) {
			PopoutAvailability::forget_if_remembered( $agent_id );
		}

		return $this->respond( $result );
	}

	/**
	 * PATCH /agents/{agent_id} — update an agent.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function update_agent( WP_REST_Request $request ) {
		$existing = $this->guard_site_agent(
			AgentsLib::instance()->agents()->get( (string) $request['agent_id'] )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		// Provenance and site binding are set once at create time and are not
		// the browser's to change.
		$fields = $this->collect_fields( $request );
		if ( isset( $fields['metadata'] ) && is_array( $fields['metadata'] ) ) {
			unset(
				$fields['metadata']['created_by'],
				$fields['metadata'][ self::METADATA_CLIENT_KEY ]
			);
		}

		$merged = $this->merge_agent_fields( $existing, $fields );
		$result = AgentsLib::instance()->agents()->update( (string) $request['agent_id'], $fields );
		if ( ! is_wp_error( $result ) ) {
			if ( $this->patch_affects_kb_grounding( $fields ) ) {
				$indexing = KbIndexing::instance();
				$before   = $indexing->fields_have_site_kb_grounding( $existing );
				$after    = $indexing->fields_have_site_kb_grounding( $merged );
				if ( $before !== $after ) {
					$indexing->sync_from_agent_fields( $merged );
				}
			}
			// Onboarding migrates a pre-existing record onto the canonical
			// template via PATCH, so an update can be the moment the site
			// becomes popout-eligible.
			$this->sync_popout_availability(
				is_array( $result ) ? $result : $merged,
				$merged,
				$this->is_coworker_template_agent( $existing )
			);
		}

		return $this->respond( $result );
	}

	/**
	 * DELETE /agents/{agent_id} — delete an agent.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function delete_agent( WP_REST_Request $request ) {
		$existing = $this->guard_site_agent(
			AgentsLib::instance()->agents()->get( (string) $request['agent_id'] )
		);
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}

		$result = AgentsLib::instance()->agents()->delete( (string) $request['agent_id'] );
		if ( ! is_wp_error( $result ) ) {
			// Only the agent the launcher is pointing at matters here. A site can
			// hold several canonical-template agents (an onboarding leftover, a
			// duplicate); deleting one of the others must not blank the launcher.
			PopoutAvailability::forget_if_remembered( (string) $request['agent_id'] );
		}

		return $this->respond( $result );
	}

	/**
	 * Whether an agent record is the canonical Coworker template.
	 *
	 * @param array<string, mixed> $agent Agent record.
	 *
	 * @return bool
	 */
	private function is_coworker_template_agent( array $agent ): bool {
		$metadata = isset( $agent['metadata'] ) && is_array( $agent['metadata'] )
			? $agent['metadata']
			: array();
		$template = isset( $metadata['agent_template'] ) ? (string) $metadata['agent_template'] : '';

		return in_array( $template, self::COWORKER_TEMPLATE_IDS, true );
	}

	/**
	 * Write or clear the durable popout flag from an agent record.
	 *
	 * @param mixed                $agent           Gateway record (may omit metadata).
	 * @param array<string, mixed> $fallback_fields Fields to read template from when $agent has none.
	 * @param bool                 $was_canonical   Whether the pre-change record was canonical.
	 *
	 * @return void
	 */
	private function sync_popout_availability( $agent, array $fallback_fields = array(), bool $was_canonical = false ): void {
		if ( ! is_array( $agent ) ) {
			return;
		}

		$record = $agent;
		if ( ! isset( $record['metadata'] ) && isset( $fallback_fields['metadata'] ) ) {
			$record['metadata'] = $fallback_fields['metadata'];
		}

		$id = isset( $record['id'] ) ? (string) $record['id'] : '';
		if ( '' !== $id && $this->is_coworker_template_agent( $record ) ) {
			PopoutAvailability::remember( $id );
			return;
		}

		// The edit took this agent off the canonical template. That only hides
		// the launcher if this was the agent the launcher pointed at — another
		// canonical agent may still be the remembered one.
		if ( $was_canonical && '' !== $id ) {
			PopoutAvailability::forget_if_remembered( $id );
		}
	}

	/**
	 * Persist the first canonical agent id found in a list page.
	 *
	 * Only fills an empty slot. The app pages through the whole list and adopts
	 * the first canonical agent it sees across every page; overwriting here
	 * would leave the launcher pointing at a later page's duplicate instead, so
	 * the first page to carry one wins and later pages leave it alone. The
	 * remembered id is cleared when its agent is deleted or 404s, which reopens
	 * discovery for the next walk.
	 *
	 * @param array<int, mixed> $rows Site-scoped agent rows.
	 *
	 * @return void
	 */
	private function remember_canonical_in_rows( array $rows ): void {
		if ( '' !== PopoutAvailability::remembered_agent_id() ) {
			return;
		}

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! $this->is_coworker_template_agent( $row ) ) {
				continue;
			}

			$id = isset( $row['id'] ) ? (string) $row['id'] : '';
			if ( '' !== $id ) {
				PopoutAvailability::remember( $id );
				return;
			}
		}
	}

	/**
	 * Whether a library/guard result is an HTTP 404.
	 *
	 * @param mixed $result Library or guard result.
	 *
	 * @return bool
	 */
	private function is_not_found_error( $result ): bool {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}

		$data = $result->get_error_data();

		return is_array( $data ) && isset( $data['status'] ) && 404 === (int) $data['status'];
	}

	/**
	 * POST /debug/reset-agents — delete this plugin's agents and sessions.
	 *
	 * Debug-only (the route is only registered when WPE_HUB_DEBUG is set). Does
	 * not touch the knowledge base — the client pairs this with the kb-settings
	 * reset when the combined action is chosen.
	 *
	 * Deliberately does not use the library's `delete_all()`. That helper scopes
	 * server-side only, and `RestClient::metadata_filter()` emits a single
	 * metadata key => value pair, so a client-id scope cannot also constrain
	 * `created_by`. Sibling plugins stamp the same `wpe_plugin_client_id` on the
	 * same site (Power Chatbot's provisioner uses the identical key), so a
	 * client-id-only `delete_all` would delete their agents and sessions too.
	 * Resolving our own ids first applies both halves of the scope, matching
	 * every other read path in this controller.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function reset_agents( WP_REST_Request $request ) {
		unset( $request );

		$agent_ids = $this->site_coworker_agent_ids();
		if ( is_wp_error( $agent_ids ) ) {
			return $agent_ids;
		}

		$sessions_deleted = $this->delete_sessions_for_agents( $agent_ids );

		$agents_deleted = 0;
		foreach ( $agent_ids as $agent_id ) {
			if ( ! is_wp_error( AgentsLib::instance()->agents()->delete( $agent_id ) ) ) {
				++$agents_deleted;
			}
		}

		PopoutAvailability::bust_agent_cache();

		return new WP_REST_Response(
			array(
				'ok'               => true,
				'agents_deleted'   => $agents_deleted,
				'sessions_deleted' => $sessions_deleted,
			),
			200
		);
	}

	/**
	 * Delete every session belonging to the given agents.
	 *
	 * Re-lists the first page each pass rather than following the cursor, so the
	 * shrinking result set cannot drift past rows. Bounded by
	 * {@see self::RESET_MAX_PASSES}; stops early when a pass deletes nothing,
	 * since re-fetching would return the same page.
	 *
	 * @param string[] $agent_ids Agent ids owned by this site's Coworker.
	 *
	 * @return int The number of sessions deleted.
	 */
	private function delete_sessions_for_agents( array $agent_ids ): int {
		$deleted = 0;

		foreach ( $agent_ids as $agent_id ) {
			for ( $pass = 0; $pass < self::RESET_MAX_PASSES; $pass++ ) {
				$result = AgentsLib::instance()->sessions()->list(
					array( 'agent_id' => $agent_id ),
					$this->created_by_filter()
				);
				if ( is_wp_error( $result ) ) {
					break;
				}

				$rows = $this->list_rows( $result );
				if ( array() === $rows ) {
					break;
				}

				$progress = $this->delete_session_rows( $rows );
				$deleted += $progress;
				if ( 0 === $progress ) {
					break;
				}
			}
		}

		return $deleted;
	}

	/**
	 * Delete every identifiable session in one list page.
	 *
	 * @param array<int, mixed> $rows Session rows from one list page.
	 *
	 * @return int Count of sessions successfully deleted from this page.
	 */
	private function delete_session_rows( array $rows ): int {
		$deleted = 0;

		foreach ( $rows as $row ) {
			$id = ( is_array( $row ) && isset( $row['id'] ) && is_string( $row['id'] ) ) ? $row['id'] : '';
			if ( '' === $id ) {
				continue;
			}
			if ( ! is_wp_error( AgentsLib::instance()->sessions()->delete( $id ) ) ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * GET /agents/health — flag agents grounded on missing collections or using
	 * unavailable models.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function health() {
		$scope = $this->client_id_filter();
		if ( is_wp_error( $scope ) ) {
			return $scope;
		}

		$agents = AgentsLib::instance()->agents()->list( array(), $scope );
		if ( is_wp_error( $agents ) ) {
			return $agents;
		}

		$agents = $this->filter_site_agents( $agents );
		$rows   = $this->list_rows( $agents );

		// If the catalog can't be fetched (transient gateway error), surface that
		// rather than treating an empty list as "every model/collection is gone"
		// and flagging all agents broken during a passing outage.
		$collections = Catalog::collections();
		if ( is_wp_error( $collections ) ) {
			return $collections;
		}
		$models = Catalog::models();
		if ( is_wp_error( $models ) ) {
			return $models;
		}
		$collection_ids = wp_list_pluck( $collections, 'id' );
		$model_ids      = wp_list_pluck( $models, 'id' );

		$report = array();
		foreach ( $rows as $agent ) {
			if ( ! is_array( $agent ) ) {
				continue;
			}
			$report[] = $this->agent_health( $agent, $collection_ids, $model_ids );
		}

		return new WP_REST_Response( array( 'data' => $report ), 200 );
	}

	/**
	 * Compute the health entry for a single agent.
	 *
	 * @param array<string, mixed> $agent          Agent record.
	 * @param array<int, string>   $collection_ids Live collection IDs.
	 * @param array<int, string>   $model_ids      Live model IDs.
	 *
	 * @return array<string, mixed>
	 */
	private function agent_health( array $agent, array $collection_ids, array $model_ids ): array {
		$issues = array();

		$model = isset( $agent['model'] ) ? (string) $agent['model'] : '';
		if ( '' !== $model && ! in_array( $model, $model_ids, true ) ) {
			/* translators: %s: model id. */
			$issues[] = sprintf( __( 'Model "%s" is not available.', 'power-coworker' ), $model );
		}

		$tools  = isset( $agent['tools'] ) && is_array( $agent['tools'] ) ? $agent['tools'] : array();
		$issues = array_merge( $issues, $this->collect_kb_tool_issues( $tools, $collection_ids ) );

		return array(
			'id'     => isset( $agent['id'] ) ? (string) $agent['id'] : '',
			'name'   => isset( $agent['name'] ) ? (string) $agent['name'] : '',
			'ok'     => array() === $issues,
			'issues' => $issues,
		);
	}

	/**
	 * Collect health issues for knowledge-base tools referencing missing collections.
	 *
	 * @param array<int, mixed>  $tools          Agent tool definitions.
	 * @param array<int, string> $collection_ids Live collection IDs.
	 *
	 * @return array<int, string>
	 */
	private function collect_kb_tool_issues( array $tools, array $collection_ids ): array {
		$issues = array();

		foreach ( $tools as $tool ) {
			if ( ! is_array( $tool ) || 'knowledge_base' !== ( $tool['type'] ?? null ) ) {
				continue;
			}

			$collection_id = isset( $tool['collection_id'] ) ? (string) $tool['collection_id'] : '';
			if ( '' !== $collection_id && ! in_array( $collection_id, $collection_ids, true ) ) {
				/* translators: %s: collection id. */
				$issues[] = sprintf( __( 'Grounded on collection "%s", which no longer exists.', 'power-coworker' ), $collection_id );
			}
		}

		return $issues;
	}

	/**
	 * Merge a PATCH payload over an existing agent for grounding-flag sync.
	 *
	 * Partial updates omit tools/metadata; the merged view reflects the post-save
	 * state without requiring the gateway round-trip.
	 *
	 * @param array<string, mixed> $existing Stored agent record.
	 * @param array<string, mixed> $patch    Fields from the PATCH body.
	 *
	 * @return array<string, mixed>
	 */
	private function merge_agent_fields( array $existing, array $patch ): array {
		$merged = $existing;

		foreach ( $patch as $key => $value ) {
			$merged[ $key ] = $value;
		}

		return $merged;
	}

	/**
	 * Whether a PATCH payload can change Coworker KB grounding state.
	 *
	 * Model-only composer updates while indexing is deferred omit tools and
	 * grounding metadata; those must not resync the enable flag from a still-
	 * ungrounded merged agent. The gateway merges metadata per key, so a payload
	 * that only touches other metadata keys (e.g. `tools_hash`) preserves
	 * `grounding_kbs`.
	 *
	 * @param array<string, mixed> $fields PATCH body fields.
	 *
	 * @return bool
	 */
	private function patch_affects_kb_grounding( array $fields ): bool {
		if ( array_key_exists( 'tools', $fields ) ) {
			return true;
		}

		if ( ! array_key_exists( 'metadata', $fields ) || ! is_array( $fields['metadata'] ) ) {
			return false;
		}

		return array_key_exists( KbIndexing::GROUNDING_KBS_META_KEY, $fields['metadata'] );
	}

	/**
	 * Collect the allowed agent fields from the request body.
	 *
	 * `project_id` is left to the shared agents library, which defaults it to
	 * the site's bound project when the caller doesn't supply one explicitly; an
	 * explicit value in the body still passes through for project reassignment.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return array<string, mixed>
	 */
	private function collect_fields( WP_REST_Request $request ): array {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = array();
		}

		$fields = array();
		foreach ( self::ALLOWED_FIELDS as $key ) {
			if ( array_key_exists( $key, $params ) ) {
				$fields[ $key ] = $params[ $key ];
			}
		}

		if ( isset( $fields['tools'] ) && is_array( $fields['tools'] ) ) {
			// Intentional: the gateway also normalizes tool schemas, but we coerce
			// here too so the payload this proxy forwards is already provider-safe
			// and does not depend on gateway-side normalization.
			$fields['tools'] = self::normalize_schema( $fields['tools'] );
		}

		return $fields;
	}

	/**
	 * Coerce JSON Schema `properties` back to objects within a decoded value.
	 *
	 * WordPress decodes the request body with `json_decode( $body, true )`, which
	 * turns an empty JSON object `{}` into an empty PHP `array()`; re-encoding it
	 * for the gateway then emits `[]`. Providers (Anthropic) reject a tool whose
	 * `input_schema.properties` is an array rather than a dictionary. This walks
	 * tool schemas and casts any empty-array `properties` to an object so it
	 * round-trips as `{}`. Recurses through nested schemas (property values,
	 * `items`, `anyOf`/`allOf`/`oneOf` branches) via the generic descent.
	 *
	 * @param mixed $node A decoded JSON Schema node (array or scalar).
	 *
	 * @return mixed The node with empty `properties` coerced to objects.
	 */
	private static function normalize_schema( $node ) {
		if ( ! is_array( $node ) ) {
			return $node;
		}

		foreach ( $node as $key => $value ) {
			if ( 'properties' === $key ) {
				if ( array() === $value ) {
					$node[ $key ] = new \stdClass();
					continue;
				}
				if ( is_array( $value ) ) {
					foreach ( $value as $prop_key => $prop_value ) {
						$value[ $prop_key ] = self::normalize_schema( $prop_value );
					}
					$node[ $key ] = $value;
				}
				continue;
			}

			$node[ $key ] = self::normalize_schema( $value );
		}

		return $node;
	}
}
