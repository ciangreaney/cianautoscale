<?php
/**
 * Knowledge Base indexing settings: storage, post-type selection, and the
 * save-time orchestration of index changes.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WPE\AI\KnowledgeBase\Sync\CollectionManager;
use WPE\AI\KnowledgeBase\Sync\Plugin as SyncPlugin;
use WPE\AI\KnowledgeBase\Sync\RestClient;

/**
 * Owns the kb-sync enabled toggle and drives indexing when it changes.
 *
 * Which post types are indexed is declared by consumers on the
 * `wpe/knowledgebase/indexed_post_types` filter (chatbot, Coworker, etc.).
 * POST `/settings` only toggles `enabled`; it does not configure post types.
 *
 * @since 0.1.0
 */
class Settings {

	/**
	 * Non-autoloaded option storing the selected post-type slugs.
	 *
	 * @var string
	 */
	const OPTION_POST_TYPES = 'wpe_kb_settings_post_types';

	/**
	 * Built-in post types that are never offered for indexing.
	 *
	 * @var string[]
	 */
	const INTERNAL_TYPES = array(
		'attachment',
		'revision',
		'nav_menu_item',
		'custom_css',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_block',
		'wp_template',
		'wp_template_part',
		'wp_global_styles',
		'wp_navigation',
		'wp_font_family',
		'wp_font_face',
	);

	/**
	 * Register library hooks owned by Settings.
	 *
	 * Post-type selection is supplied by consumers (e.g. the chatbot plugin)
	 * via the `wpe/knowledgebase/indexed_post_types` filter — this class no
	 * longer registers that filter itself.
	 *
	 * @return void
	 */
	public function register(): void {
		// Intentionally empty — see class docblock.
	}

	/**
	 * The current settings payload for the admin UI / REST.
	 *
	 * @return array<string, mixed> Settings payload.
	 */
	public function get(): array {
		return array(
			'enabled'    => $this->sync()->is_enabled(),
			'connected'  => $this->is_connected(),
			'post_types' => $this->available_post_types(),
			'status'     => $this->sync()->sync_engine()->status()->to_array(),
		);
	}

	/**
	 * Assemble the full Knowledge Base state for the debug panel.
	 *
	 * Surfaces connection/identity, the resolved collection binding, the
	 * grounding description we would push, the selected post types, and the raw
	 * sync state/status — everything needed to understand current state.
	 *
	 * @return array<string, mixed> Debug payload.
	 */
	public function debug(): array {
		$sync        = $this->sync();
		$collections = $sync->collections();
		$binding     = $collections->binding();
		$selected    = $this->selected_post_types();

		// CollectionManager builds the pushed payloads from the filtered
		// indexable set (PostQuery::indexable_post_types), not the raw
		// selection, so derive the "expected" debug payloads from the same
		// source — otherwise a `wpe/knowledgebase/indexed_post_types` filter
		// makes the debug panel disagree with what is actually sent.
		$indexable            = $sync->post_query()->indexable_post_types();
		$expected_description = $sync->collection_description()->build( $indexable );
		$expected_metadata    = $sync->collection_metadata()->build( $indexable );
		$site                 = $this->site_record( $sync );
		$collection_data      = $this->collection_data( $sync, $binding['collection_id'] );

		$description_match = false;
		$metadata_match    = false;
		if ( '' !== $binding['collection_id'] && ! isset( $collection_data['error'] ) ) {
			$description_match = isset( $collection_data['description'] )
				&& $expected_description === (string) $collection_data['description'];
			$stored_metadata   = isset( $collection_data['metadata'] ) && is_array( $collection_data['metadata'] )
				? $collection_data['metadata']
				: array();
			$metadata_match    = $collections->metadata_matches( $expected_metadata, $stored_metadata );
		}

		$debug = array(
			'enabled'              => $sync->is_enabled(),
			'connected'            => $this->is_connected(),
			'gateway_url'          => class_exists( '\WpeAuthCore' ) ? (string) \WpeAuthCore::gateway_url() : '',
			'account_id'           => (string) get_option( 'wpe_auth_account_id', '' ),
			'project_id'           => $binding['project_id'],
			'site'                 => $site,
			'selected_post_types'  => $selected,
			'indexable_post_types' => $indexable,
			'metadata_version'     => CollectionManager::METADATA_RECONCILE_VERSION,
			'description_match'    => $description_match,
			'metadata_match'       => $metadata_match,
			'collection'           => array(
				'bound'     => '' !== $binding['collection_id'],
				'id'        => $binding['collection_id'],
				'site_hash' => $binding['site_hash'],
			),
			'collection_data'      => $collection_data,
			'status'               => $sync->sync_engine()->status()->to_array(),
			'sync_state'           => $sync->sync_state()->get(),
		);

		if ( ! $description_match ) {
			$debug['expected_description'] = $expected_description;
		}
		if ( ! $metadata_match ) {
			$debug['expected_metadata'] = $expected_metadata;
		}

		return $debug;
	}

	/**
	 * Debug-only: the raw collections list the gateway returns for this project.
	 *
	 * Returned with the envelope untouched so the debug UI shows exactly what the
	 * gateway sends — useful for diagnosing collection/project drift (e.g. an
	 * agent bound to a collection from another project). A WP_Error is normalised
	 * to an error descriptor so the JSON payload stays readable.
	 *
	 * @return array<string, mixed> The gateway list response, or an error descriptor.
	 */
	public function raw_collections(): array {
		$result = $this->sync()->rest_client()->list_collections();
		if ( is_wp_error( $result ) ) {
			return array(
				'error'   => $result->get_error_code(),
				'message' => $result->get_error_message(),
			);
		}

		return $result;
	}

	/**
	 * Run a search against the bound collection (debug panel).
	 *
	 * Resolves the bound collection and queries it via the gateway search
	 * endpoint, returning the decoded results. Normalises the no-query and
	 * no-collection cases, and WP_Error, to an error descriptor so the JSON
	 * payload stays readable.
	 *
	 * @param string $query Search query text.
	 *
	 * @return array<string, mixed> Search results, or an error descriptor.
	 */
	public function search( string $query ): array {
		$query = trim( $query );

		if ( '' === $query ) {
			return array(
				'error'   => 'empty_query',
				'message' => __( 'A search query is required.', 'wpe-kb-sync' ),
			);
		}

		$sync          = $this->sync();
		$collection_id = $sync->collections()->collection_id();

		if ( '' === $collection_id ) {
			return array(
				'error'   => 'no_collection',
				'message' => __( 'No Knowledge Base collection is bound.', 'wpe-kb-sync' ),
			);
		}

		$response = $sync->rest_client()->search_collection( $collection_id, $query );

		if ( is_wp_error( $response ) ) {
			return $this->error_descriptor( $response );
		}

		return $response;
	}

	/**
	 * Fetch the bound collection's live gateway response (debug panel).
	 *
	 * Calls `GET /v1/kb/collections/{id}`, surfacing the gateway's document count
	 * and index size (live from the search index) plus the collection's created/
	 * updated timestamps — i.e. how many entries the index actually holds. Returns
	 * an unbound marker when no collection is bound, or an error descriptor on
	 * failure. Network call — only reached on the debug-gated endpoint.
	 *
	 * @param SyncPlugin $sync          The sync orchestrator.
	 * @param string     $collection_id The bound collection ID (may be empty).
	 *
	 * @return array<string, mixed> Collection data, an unbound marker, or an error.
	 */
	private function collection_data( SyncPlugin $sync, string $collection_id ): array {
		if ( '' === $collection_id ) {
			return array( 'bound' => false );
		}

		$response = $sync->rest_client()->get_collection( $collection_id );

		if ( is_wp_error( $response ) ) {
			return $this->error_descriptor( $response );
		}

		return $response;
	}

	/**
	 * Fetch the live gateway site record for the debug panel.
	 *
	 * Calls `GET /v1/sites/{id}` so the panel can show the gateway's
	 * primary `kb_collection_id` (BEES-434) and confirm it matches the local
	 * binding. Network call — only reached on the debug-gated endpoint. WP_Error
	 * is normalised to an error descriptor so the JSON payload stays readable.
	 *
	 * @param SyncPlugin $sync The sync orchestrator.
	 *
	 * @return array<string, mixed> The site object, or an error descriptor.
	 */
	private function site_record( SyncPlugin $sync ): array {
		$response = $sync->rest_client()->get_site();

		if ( is_wp_error( $response ) ) {
			return $this->error_descriptor( $response );
		}

		return $response;
	}

	/**
	 * Reduce a WP_Error to a compact descriptor for the debug JSON payload.
	 *
	 * @param \WP_Error $error The error to describe.
	 *
	 * @return array<string, int|string> Error descriptor with `error` and `message` keys.
	 */
	private function error_descriptor( \WP_Error $error ): array {
		return array(
			'error'   => $error->get_error_code(),
			'message' => $error->get_error_message(),
		);
	}

	/**
	 * The post-type slugs currently selected for indexing.
	 *
	 * Resolved through {@see PostQuery::indexable_post_types()} so any
	 * `wpe/knowledgebase/indexed_post_types` filter (e.g. chatbot settings)
	 * is honoured.
	 *
	 * @return string[] Selected slugs.
	 */
	public function selected_post_types(): array {
		return $this->sync()->post_query()->indexable_post_types();
	}

	/**
	 * Default selection: every public, offerable post type.
	 *
	 * @return string[] Slugs.
	 */
	public function default_slugs(): array {
		return $this->default_post_types();
	}

	/**
	 * Sanitise and intersect raw slugs with the offerable post-type set.
	 *
	 * @param array<int, mixed> $slugs Raw slugs from a settings payload.
	 *
	 * @return string[] Clean, offerable slugs.
	 */
	public function resolve_slugs( array $slugs ): array {
		return array_values( array_intersect( $this->all_indexable_types(), $this->sanitize_slugs( $slugs ) ) );
	}

	/**
	 * All offerable post types with their selection state, for the UI.
	 *
	 * @return array<int, array{slug: string, label: string, public: bool, indexed: bool}>
	 */
	public function available_post_types(): array {
		$selected = $this->selected_post_types();
		return $this->catalog_for_selection( $selected );
	}

	/**
	 * All offerable post types with indexed flags for a given selection.
	 *
	 * @param string[] $selected Slugs currently indexed.
	 *
	 * @return array<int, array{slug: string, label: string, public: bool, indexed: bool}>
	 */
	public function catalog_for_selection( array $selected ): array {
		$out = array();

		foreach ( $this->post_type_objects() as $object ) {
			$slug = (string) $object->name;

			$out[] = array(
				'slug'    => $slug,
				'label'   => $this->type_label( $object ),
				'public'  => (bool) $object->public,
				'indexed' => in_array( $slug, $selected, true ),
			);
		}

		// Public types first, then private; alphabetical by label within each group.
		usort(
			$out,
			static function ( array $a, array $b ): int {
				if ( $a['public'] !== $b['public'] ) {
					return $a['public'] ? -1 : 1;
				}

				return strcasecmp( $a['label'], $b['label'] );
			}
		);

		return $out;
	}

	/**
	 * Persist the enabled toggle and reconcile indexing when it changes.
	 *
	 * Post-type scope is owned by `wpe/knowledgebase/indexed_post_types`
	 * consumers; this method ignores any legacy `post_types` key in the body.
	 *
	 * @param array<string, mixed> $input Raw input with optional `enabled` (bool).
	 *
	 * @return array<string, mixed> The updated settings payload.
	 */
	public function save( array $input ): array {
		$was_enabled = $this->sync()->is_enabled();
		$enabled     = isset( $input['enabled'] ) ? (bool) $input['enabled'] : $was_enabled;

		$this->sync()->set_enabled( $enabled );
		$this->apply_changes( array(), array(), $was_enabled, $enabled );

		return $this->get();
	}

	/**
	 * Full reset: delete this site's collection and return it to a first-run state.
	 *
	 * Deletes this site's remote collection(s) (best-effort, scoped by the site's
	 * deterministic collection name so sibling sites sharing the project are left
	 * untouched) and clears the local binding and sync cursor — even when a remote
	 * delete fails — then resets the user-facing settings (post-type selection and
	 * the enabled toggle) so the next enable rebuilds everything from scratch.
	 * Intended for the debug panel.
	 *
	 * @return array<string, mixed> The post-reset settings payload.
	 */
	public function reset(): array {
		$sync = $this->sync();

		// Debug "Full reset": delete this site's own collection(s) — scoped by name,
		// not every collection in the shared project — plus any stale-bound copy.
		// Best-effort; the local clears below guarantee the binding and cursor are
		// forgotten even if a delete fails.
		$operation = $this->delete_site_collections( $sync );
		$sync->collections()->clear();
		$sync->sync_state()->clear();

		delete_option( self::OPTION_POST_TYPES );
		$sync->set_enabled( false );

		return array_merge( $this->get(), array( 'operation' => $operation ) );
	}

	/**
	 * Debug-only: delete EVERY Knowledge Base collection in the site's project.
	 *
	 * Unlike {@see reset()} — which is scoped to this site's own collection by
	 * name — this removes all collections the gateway lists for the project,
	 * including those owned by sibling sites sharing the project. It exists to
	 * recover a project whose collections have drifted (e.g. an agent bound to an
	 * orphaned collection left over from a previous project). Destructive and
	 * irreversible; gated behind the debug flag at the REST layer. This site's
	 * local binding, cursor, and settings are cleared afterwards since its own
	 * collection is among those removed.
	 *
	 * @return array<string, mixed> The post-clear settings payload.
	 */
	public function clear_project_collections(): array {
		$sync = $this->sync();

		$operation = $this->delete_all_collections( $sync );
		$sync->collections()->clear();
		$sync->sync_state()->clear();

		delete_option( self::OPTION_POST_TYPES );
		$sync->set_enabled( false );

		return array_merge( $this->get(), array( 'operation' => $operation ) );
	}

	/**
	 * Delete this site's Knowledge Base collection(s).
	 *
	 * The standard reset only clears the currently-bound collection; this also
	 * removes any collection whose deterministic name matches this site (e.g. a
	 * stale binding), returning it to a clean slate. It is deliberately scoped to
	 * this site's own collection name: collections are project-scoped and multiple
	 * sites can share a project, so deleting every listed collection would wipe
	 * sibling sites' Knowledge Bases. Each delete is best-effort — a failure on one
	 * collection does not abort the rest or the surrounding local reset.
	 *
	 * @param SyncPlugin $sync The KB Sync orchestrator.
	 *
	 * @return array{listed: int, deleted: int, failed: int, error?: string} Operation summary; `error` is set (with zeroed counts) when the collection list could not be fetched.
	 */
	private function delete_site_collections( SyncPlugin $sync ): array {
		$client = $sync->rest_client();
		$list   = $client->list_collections();
		if ( is_wp_error( $list ) ) {
			return array(
				'listed'  => 0,
				'deleted' => 0,
				'failed'  => 0,
				'error'   => $list->get_error_code(),
			);
		}

		$own_name = $sync->collections()->collection_name();
		$targets  = array();
		foreach ( $this->collections_from( $list ) as $collection ) {
			if (
				is_array( $collection )
				&& isset( $collection['name'], $collection['id'] )
				&& $collection['name'] === $own_name
				&& is_string( $collection['id'] )
				&& '' !== $collection['id']
			) {
				$targets[] = $collection['id'];
			}
		}

		return $this->delete_collections( $client, $targets );
	}

	/**
	 * Delete every Knowledge Base collection the gateway lists for the project.
	 *
	 * Unlike {@see delete_site_collections()}, this applies no name filter — it
	 * removes all collections in the project, including sibling sites'. Each
	 * delete is best-effort: a failure on one collection does not abort the rest.
	 *
	 * @param SyncPlugin $sync The KB Sync orchestrator.
	 *
	 * @return array{listed: int, deleted: int, failed: int, error?: string} Operation summary; `error` is set (with zeroed counts) when the collection list could not be fetched.
	 */
	private function delete_all_collections( SyncPlugin $sync ): array {
		$client = $sync->rest_client();
		$list   = $client->list_collections();
		if ( is_wp_error( $list ) ) {
			return array(
				'listed'  => 0,
				'deleted' => 0,
				'failed'  => 0,
				'error'   => $list->get_error_code(),
			);
		}

		$targets = array();
		foreach ( $this->collections_from( $list ) as $collection ) {
			if (
				is_array( $collection )
				&& isset( $collection['id'] )
				&& is_string( $collection['id'] )
				&& '' !== $collection['id']
			) {
				$targets[] = $collection['id'];
			}
		}

		return $this->delete_collections( $client, $targets );
	}

	/**
	 * Extract the collection rows from a gateway list response.
	 *
	 * The gateway returns them under `collections` (see the ListCollectionsResponse
	 * schema in the gateway OpenAPI spec). A `data` fallback is kept for resilience
	 * against edge/older response shapes.
	 *
	 * @param array<string, mixed> $response Decoded list response.
	 *
	 * @return array<int, mixed> The collection rows.
	 */
	private function collections_from( array $response ): array {
		if ( isset( $response['collections'] ) && is_array( $response['collections'] ) ) {
			return $response['collections'];
		}
		if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			return $response['data'];
		}

		return array();
	}

	/**
	 * Delete a list of collection IDs, best-effort, tallying the outcome.
	 *
	 * @param RestClient $client The KB Sync gateway client.
	 * @param string[]   $ids    Collection IDs to delete.
	 *
	 * @return array{listed: int, deleted: int, failed: int} Operation summary.
	 */
	private function delete_collections( RestClient $client, array $ids ): array {
		$deleted = 0;
		$failed  = 0;

		foreach ( $ids as $id ) {
			if ( is_wp_error( $client->delete_collection( $id ) ) ) {
				++$failed;
			} else {
				++$deleted;
			}
		}

		return array(
			'listed'  => count( $ids ),
			'deleted' => $deleted,
			'failed'  => $failed,
		);
	}

	/**
	 * Reconcile the index after a settings change.
	 *
	 * @param string[] $removed     Post types removed from the selection.
	 * @param string[] $added       Post types added to the selection.
	 * @param bool     $was_enabled Whether indexing was enabled before the save.
	 * @param bool     $enabled     Whether indexing is enabled after the save.
	 *
	 * @return void
	 */
	private function apply_changes( array $removed, array $added, bool $was_enabled, bool $enabled ): void {
		if ( ! empty( $removed ) ) {
			do_action( 'wpe/knowledgebase/empty', $removed );
		}

		// Keep both the structured metadata and legacy grounding description in
		// step with the indexed post types. Toggling `enabled` alone leaves both
		// identical, so skip the network call in that case.
		if ( ! empty( $removed ) || ! empty( $added ) ) {
			$this->sync()->collections()->refresh_metadata();
		}

		if ( ! $enabled ) {
			return;
		}

		if ( ! $was_enabled ) {
			do_action( 'wpe/knowledgebase/trigger_index', true );
		} elseif ( ! empty( $added ) ) {
			do_action( 'wpe/knowledgebase/trigger_index', $added );
		}
	}

	/**
	 * Default selection: every public, offerable post type.
	 *
	 * @return string[] Slugs.
	 */
	private function default_post_types(): array {
		$out = array();

		foreach ( $this->post_type_objects() as $object ) {
			if ( (bool) $object->public ) {
				$out[] = (string) $object->name;
			}
		}

		return $out;
	}

	/**
	 * All offerable post-type slugs (public and private, minus internals).
	 *
	 * @return string[] Slugs.
	 */
	private function all_indexable_types(): array {
		$out = array();

		foreach ( $this->post_type_objects() as $object ) {
			$out[] = (string) $object->name;
		}

		return $out;
	}

	/**
	 * Registered post-type objects, excluding internal/non-content types.
	 *
	 * @return array<int, object> Post-type objects.
	 */
	private function post_type_objects(): array {
		$objects = get_post_types( array(), 'objects' );
		$out     = array();

		foreach ( $objects as $object ) {
			if ( in_array( (string) $object->name, self::INTERNAL_TYPES, true ) ) {
				continue;
			}

			if ( ! (bool) $object->public && ! (bool) $object->show_ui ) {
				continue;
			}

			$out[] = $object;
		}

		return $out;
	}

	/**
	 * Resolve a display label for a post-type object.
	 *
	 * @param object $post_type Post-type object.
	 *
	 * @return string Label.
	 */
	private function type_label( $post_type ): string {
		if ( isset( $post_type->labels->name ) && '' !== (string) $post_type->labels->name ) {
			return (string) $post_type->labels->name;
		}

		return isset( $post_type->label ) ? (string) $post_type->label : (string) $post_type->name;
	}

	/**
	 * Sanitise an array of raw post-type slugs.
	 *
	 * @param array<int, mixed> $slugs Raw slugs.
	 *
	 * @return string[] Clean, unique slugs.
	 */
	private function sanitize_slugs( array $slugs ): array {
		$clean = array();

		foreach ( $slugs as $slug ) {
			$key = sanitize_key( (string) $slug );

			if ( '' !== $key ) {
				$clean[] = $key;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Whether the site is connected to WP Engine services.
	 *
	 * @return bool
	 */
	private function is_connected(): bool {
		return function_exists( 'wpe_auth_is_connected' ) && wpe_auth_is_connected();
	}

	/**
	 * The sync library orchestrator.
	 *
	 * @return SyncPlugin
	 */
	private function sync(): SyncPlugin {
		return SyncPlugin::instance();
	}
}
