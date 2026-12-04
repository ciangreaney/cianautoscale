<?php
/**
 * High-level CRUD facade for managed agents.
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * The library's primary entry point: create, read, list, update, and delete
 * agents through the AI Gateway.
 *
 * Wraps {@see RestClient} with required-field validation and knowledge-base
 * grounding normalisation, while passing every other field straight through to
 * the gateway so the facade stays forward-compatible with new agent fields and
 * payload-compatible with existing consumers (e.g. the chatbot's provisioner,
 * which sends `name`, `model`, `system_prompt`, and `metadata`).
 *
 * All methods return a decoded response array on success or a {@see WP_Error}
 * on failure; callers must check with `is_wp_error()`.
 *
 * This facade performs no capability or authentication checks of its own: it
 * acts with the site's service credentials (via wpe-auth-core) and is callable
 * from any server-side context (cron, WP-CLI, REST handlers). Enforcing *who*
 * may invoke it is the caller's responsibility at its own trust boundary
 * (PHP-22).
 *
 * @since 0.1.0
 */
class AgentManager {

	use RequiresProjectId;

	/**
	 * Loop guard for {@see self::delete_all()} — an upper bound on list/delete
	 * passes so a persistent gateway error can never spin indefinitely.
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
	 * Create an agent.
	 *
	 * `name` and `model` are required; every other key is forwarded to the
	 * gateway. The `grounding` key may be a {@see KnowledgeBase} instance or a
	 * wire-shape array (a list of `{type: "knowledge_base", collection_id,
	 * filters}` entries); its entries are folded into `tools[]` alongside any
	 * `tools` the caller also supplied. An empty grounding is omitted.
	 *
	 * @param array<string, mixed> $fields     Agent fields. Required: `name`, `model`.
	 * @param string               $created_by Optional app identifier stamped into
	 *                                          `metadata.created_by`, so the agent can
	 *                                          later be filtered to its creator.
	 *
	 * @return array<string, mixed>|WP_Error Decoded agent on success, WP_Error on failure.
	 */
	public function create( array $fields, string $created_by = '' ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( '' === trim( (string) ( $fields['name'] ?? '' ) ) ) {
			return new WP_Error( 'wpe_agents_missing_name', __( 'An agent name is required.', 'wpe-agents' ) );
		}

		if ( '' === trim( (string) ( $fields['model'] ?? '' ) ) ) {
			return new WP_Error( 'wpe_agents_missing_model', __( 'An agent model is required.', 'wpe-agents' ) );
		}

		$fields = $this->with_required_project_id( $fields );
		if ( $fields instanceof WP_Error ) {
			return $fields;
		}

		if ( '' !== $created_by ) {
			$metadata = ( isset( $fields['metadata'] ) && is_array( $fields['metadata'] ) )
				? $fields['metadata']
				: array();

			$metadata['created_by'] = $created_by;
			$fields['metadata']     = $metadata;
		}

		$payload = $this->build_payload( $fields, true );

		$duplicate = $this->duplicate_tool_name( $payload );
		if ( null !== $duplicate ) {
			return $this->duplicate_tool_name_error( $duplicate );
		}

		return $this->client->create_agent( $payload );
	}

	/**
	 * Fetch a single agent by ID.
	 *
	 * @param string $agent_id Agent ID.
	 *
	 * @return array<string, mixed>|WP_Error Decoded agent on success, WP_Error on failure.
	 */
	public function get( string $agent_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$error = $this->require_id( $agent_id );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $this->client->get_agent( $agent_id );
	}

	/**
	 * List the agents under the caller's project.
	 *
	 * @param array<string, scalar> $query    Optional query parameters (e.g. `next_page`, `project_id`).
	 * @param array<string, scalar> $metadata Optional single metadata key => value
	 *                                         exact-match filter (e.g. filter to a
	 *                                         `created_by`); merged into the query.
	 *
	 * @return array<string, mixed>|WP_Error Decoded list envelope (`data`, `next_page`) on success, WP_Error on failure.
	 */
	public function list( array $query = array(), array $metadata = array() ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$query = $this->with_required_project_id( $query );
		if ( $query instanceof WP_Error ) {
			return $query;
		}

		return $this->client->list_agents( array_merge( $query, RestClient::metadata_filter( $metadata ) ) );
	}

	/**
	 * Partially update an agent.
	 *
	 * Omitted keys preserve the stored value; an explicit `null` clears a field
	 * (per the gateway's per-field rules). The `grounding` key accepts a
	 * {@see KnowledgeBase} instance or a wire-shape array and is folded into
	 * `tools[]`.
	 *
	 * Important: `tools[]` is a single full-replacement array on the wire —
	 * there is no way to clear or replace only the `knowledge_base` entries
	 * while leaving other stored client tools untouched. Passing `grounding`
	 * (to set or to clear, e.g. `null` or an empty {@see KnowledgeBase}) without
	 * also passing the client `tools` you want to keep will replace — or, for
	 * a clearing call, wipe — the agent's entire `tools[]` array. Callers that
	 * need to change grounding without disturbing existing client tools must
	 * fetch the agent first, keep its non-`knowledge_base` `tools[]` entries,
	 * and pass them alongside the new `grounding`/`tools` value.
	 *
	 * @param string               $agent_id Agent ID.
	 * @param array<string, mixed> $fields   Fields to update.
	 *
	 * @return array<string, mixed>|WP_Error Decoded agent on success, WP_Error on failure.
	 */
	public function update( string $agent_id, array $fields ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$error = $this->require_id( $agent_id );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		$payload = $this->build_payload( $fields, false );

		$duplicate = $this->duplicate_tool_name( $payload );
		if ( null !== $duplicate ) {
			return $this->duplicate_tool_name_error( $duplicate );
		}

		return $this->client->update_agent( $agent_id, $payload );
	}

	/**
	 * Delete an agent.
	 *
	 * @param string $agent_id Agent ID.
	 *
	 * @return array<string, mixed>|WP_Error Empty array on success, WP_Error on failure.
	 */
	public function delete( string $agent_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$error = $this->require_id( $agent_id );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $this->client->delete_agent( $agent_id );
	}

	/**
	 * Delete the agents owned by the site, optionally scoped to a metadata filter.
	 *
	 * Re-fetches the first page each pass and deletes until the list is empty,
	 * which avoids pagination-cursor drift as items are removed. Bounded by
	 * {@see self::DELETE_ALL_MAX_PASSES}. With no filter every agent is deleted;
	 * pass a single metadata key => value (e.g. `created_by`) to delete only the
	 * agents a given app created and leave others untouched. Deleting an agent
	 * also soft-deletes its sessions gateway-side.
	 *
	 * @param array<string, scalar> $metadata Optional single metadata key => value
	 *                                         exact-match filter.
	 *
	 * @return int The number of agents deleted.
	 */
	public function delete_all( array $metadata = array() ): int {
		$deleted = 0;
		$query   = $this->with_required_project_id( array() );

		if ( $query instanceof WP_Error ) {
			return $deleted;
		}

		$query = array_merge( $query, RestClient::metadata_filter( $metadata ) );

		for ( $pass = 0; $pass < self::DELETE_ALL_MAX_PASSES; $pass++ ) {
			$result = $this->client->list_agents( $query );
			if ( is_wp_error( $result ) ) {
				break;
			}

			$list = ( isset( $result['data'] ) && is_array( $result['data'] ) ) ? $result['data'] : array();
			if ( array() === $list ) {
				break;
			}

			$progress = $this->delete_agent_page( $list );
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
	 * Delete every agent in a list page and report how many were removed.
	 *
	 * @param array<int, mixed> $agents Agent rows from one list page.
	 *
	 * @return int Count of agents successfully deleted from this page.
	 */
	private function delete_agent_page( array $agents ): int {
		$deleted = 0;

		foreach ( $agents as $agent ) {
			$id = ( is_array( $agent ) && isset( $agent['id'] ) ) ? (string) $agent['id'] : '';
			if ( '' === $id ) {
				continue;
			}
			if ( ! is_wp_error( $this->client->delete_agent( $id ) ) ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Validate a non-empty agent ID.
	 *
	 * @param string $agent_id Agent ID.
	 *
	 * @return WP_Error|null WP_Error when empty, null when valid.
	 */
	private function require_id( string $agent_id ): ?WP_Error {
		if ( '' === trim( $agent_id ) ) {
			return new WP_Error( 'wpe_agents_missing_id', __( 'An agent ID is required.', 'wpe-agents' ) );
		}

		return null;
	}

	/**
	 * Normalise a CRUD field set into a gateway payload.
	 *
	 * The `grounding` key is never sent on the wire: its knowledge_base entries
	 * are folded into `tools[]` (merged after any `tools` the caller also
	 * supplied), since the gateway declares grounding as `type: knowledge_base`
	 * entries inside `tools[]` rather than as a separate field. Every other key
	 * passes through untouched so the facade tracks gateway additions
	 * automatically.
	 *
	 * @param array<string, mixed> $fields    Caller-supplied fields.
	 * @param bool                 $is_create Whether this is a create (omit empty tools) vs update (clear it).
	 *
	 * @return array<string, mixed> Gateway-ready payload.
	 */
	private function build_payload( array $fields, bool $is_create ): array {
		if ( ! array_key_exists( 'grounding', $fields ) ) {
			return $fields;
		}

		$value = $fields['grounding'];
		unset( $fields['grounding'] );

		// Only a KnowledgeBase instance, a wire-shape *list* of knowledge_base
		// tools[] entries, or null ("no entries") is valid. Any other type is
		// ignored entirely — dropping the key rather than treating it as "empty",
		// so an accidental value can never clear an agent's stored tools on
		// update. Callers clear explicitly with null or an empty KnowledgeBase.
		//
		// The list check is essential: an associative array (e.g. the legacy
		// `{ collection_id: filters }` grounding map) would survive array_merge
		// with its string keys intact and json_encode to a `{...}` object instead
		// of a `[...]` list, producing a malformed tools[] the gateway rejects.
		$is_valid = null === $value
			|| $value instanceof KnowledgeBase
			|| ( is_array( $value ) && self::is_list( $value ) );

		if ( ! $is_valid ) {
			return $fields;
		}

		if ( null === $value ) {
			$kb_entries = array();
		} else {
			$kb_entries = $value instanceof KnowledgeBase ? $value->to_array() : $value;
		}

		$existing_tools = ( isset( $fields['tools'] ) && is_array( $fields['tools'] ) ) ? $fields['tools'] : array();
		$merged_tools   = array_merge( $existing_tools, $kb_entries );

		if ( array() === $merged_tools ) {
			// Nothing to ground against and no other tools: omit on create,
			// explicit null clears the whole tools[] array on update.
			if ( $is_create ) {
				unset( $fields['tools'] );
			} else {
				$fields['tools'] = null;
			}

			return $fields;
		}

		$fields['tools'] = $merged_tools;

		return $fields;
	}

	/**
	 * Find the first tool name that appears more than once in a payload's
	 * tools[] array. Names must be unique across the whole array (client,
	 * knowledge_base, and built-in entries alike); the gateway enforces this and
	 * rejects duplicates, so catching it here fails fast client-side with a clear
	 * error rather than a generic 400. Entries without a string name are left for
	 * the gateway to validate.
	 *
	 * @param array<string, mixed> $payload Gateway-ready payload.
	 *
	 * @return string|null The duplicated name, or null when all names are unique.
	 */
	private function duplicate_tool_name( array $payload ): ?string {
		if ( ! isset( $payload['tools'] ) || ! is_array( $payload['tools'] ) ) {
			return null;
		}

		$seen = array();
		foreach ( $payload['tools'] as $tool ) {
			if ( ! is_array( $tool ) || ! isset( $tool['name'] ) || ! is_string( $tool['name'] ) ) {
				continue;
			}

			if ( isset( $seen[ $tool['name'] ] ) ) {
				return $tool['name'];
			}

			$seen[ $tool['name'] ] = true;
		}

		return null;
	}

	/**
	 * Build the duplicate-tool-name WP_Error.
	 *
	 * @param string $name The duplicated tool name.
	 *
	 * @return WP_Error
	 */
	private function duplicate_tool_name_error( string $name ): WP_Error {
		return new WP_Error(
			'wpe_agents_duplicate_tool_name',
			sprintf(
				/* translators: %s: the duplicated tool name. */
				__( 'Tool name "%s" is used more than once; tool names must be unique across the agent\'s tools.', 'wpe-agents' ),
				$name
			)
		);
	}

	/**
	 * Whether an array is a zero-indexed list. A PHP 7.4-safe stand-in for
	 * array_is_list() (PHP 8.1+), since the library targets PHP 7.4.
	 *
	 * @param array<int|string, mixed> $value Array to test.
	 *
	 * @return bool True if keys are 0, 1, 2, … in order (an empty array is a list).
	 */
	private static function is_list( array $value ): bool {
		$expected = 0;
		foreach ( array_keys( $value ) as $key ) {
			if ( $key !== $expected ) {
				return false;
			}
			++$expected;
		}

		return true;
	}
}
