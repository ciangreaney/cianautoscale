<?php
/**
 * Catalog routes: available models and knowledge-base collections.
 *
 * Used to populate the agent form (model picker, grounding collections) and the
 * Agent Health checks. Both proxy the gateway with the site service token.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Rest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Response;
use WPE\AI\Agents\Plugin as AgentsLib;

/**
 * Read-only catalog endpoints backing the agent form and health view.
 *
 * @since 0.1.0
 */
class Catalog extends Controller {

	/**
	 * Option key holding the site's KB collection binding, written by kb-sync's
	 * CollectionManager. Read (not required as a package dependency) so grounding
	 * can flag the site's own knowledge base. Mirrors
	 * `WPE\AI\KnowledgeBase\Sync\CollectionManager::OPTION_BINDING`.
	 */
	const KB_BINDING_OPTION = 'wpe_kb_sync_collection';

	/**
	 * Default indexed post types when the filter is unset (kb-sync default).
	 *
	 * @var string[]
	 */
	const KB_DEFAULT_POST_TYPES = array();

	/**
	 * Register catalog routes.
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/catalog/models',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_models' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);

		register_rest_route(
			self::REST_NAMESPACE,
			'/catalog/collections',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_collections' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	/**
	 * GET /catalog/models — the gateway's model list.
	 *
	 * @return WP_REST_Response|\WP_Error The model list, or the gateway error.
	 */
	public function get_models() {
		$models = self::models();
		if ( is_wp_error( $models ) ) {
			return $models;
		}
		return new WP_REST_Response( array( 'data' => $models ), 200 );
	}

	/**
	 * GET /catalog/collections — the site's knowledge-base collections.
	 *
	 * @return WP_REST_Response|\WP_Error The collections, or the gateway error.
	 */
	public function get_collections() {
		$collections = self::collections();
		if ( is_wp_error( $collections ) ) {
			return $collections;
		}
		return new WP_REST_Response( array( 'data' => $collections ), 200 );
	}

	/**
	 * Fetch the available models as a list of
	 * `{id, display_name, capabilities, max_output_tokens, context_window,
	 * parameters?}` entries. The agent form gates on capabilities (from which
	 * accepted upload kinds are derived client-side) and max_output_tokens (the
	 * model's output ceiling); the chat composer uses context_window to compute
	 * the context-usage indicator and `parameters.reasoning_effort.values` to
	 * drive the reasoning-effort picker. Only the fields these consumers need
	 * are projected.
	 *
	 * @return array<int, array<string, mixed>>|\WP_Error Models, or the gateway
	 *         WP_Error when the fetch fails (so callers can tell "none" from
	 *         "unavailable" rather than reporting a false empty catalog).
	 */
	public static function models() {
		$result = AgentsLib::instance()->catalog()->models();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$rows = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
		$out  = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$out[] = self::map_model_row( $row );
			}
		}

		return $out;
	}

	/**
	 * Project a gateway model row to the fields the agent form and chat composer
	 * consume.
	 *
	 * @param array<string, mixed> $row A gateway model row (guaranteed to have an id).
	 * @return array<string, mixed> The projected `{id, display_name, capabilities,
	 *         max_output_tokens, context_window, parameters?}` entry.
	 */
	private static function map_model_row( array $row ): array {
		$out = array(
			'id'                => (string) $row['id'],
			'display_name'      => isset( $row['display_name'] ) ? (string) $row['display_name'] : (string) $row['id'],
			'capabilities'      => self::string_list( $row, 'capabilities' ),
			'max_output_tokens' => isset( $row['max_output_tokens'] ) ? (int) $row['max_output_tokens'] : 0,
			'context_window'    => isset( $row['context_window'] ) ? (int) $row['context_window'] : 0,
		);

		$effort_values = self::reasoning_effort_values( $row );
		if ( array() !== $effort_values ) {
			$out['parameters'] = array(
				'reasoning_effort' => array( 'values' => $effort_values ),
			);
		}

		return $out;
	}

	/**
	 * Read the catalog-native `parameters.reasoning_effort.values` enum from a
	 * gateway model row, or an empty list when the model publishes none.
	 *
	 * @param array<string, mixed> $row A gateway model row.
	 * @return array<int, string> The published effort values.
	 */
	private static function reasoning_effort_values( array $row ): array {
		if ( ! isset( $row['parameters'] ) || ! is_array( $row['parameters'] ) ) {
			return array();
		}

		$effort = $row['parameters']['reasoning_effort'] ?? null;
		if ( ! is_array( $effort ) ) {
			return array();
		}

		return self::string_list( $effort, 'values' );
	}

	/**
	 * Coerce a row field into a list of strings, or an empty array when the field
	 * is absent or not an array.
	 *
	 * @param array<string, mixed> $row A gateway row.
	 * @param string               $key The field to read.
	 * @return array<int, string> The string list.
	 */
	private static function string_list( array $row, string $key ): array {
		return isset( $row[ $key ] ) && is_array( $row[ $key ] )
			? array_map( 'strval', $row[ $key ] )
			: array();
	}

	/**
	 * Fetch the site's KB collections for the grounding UI.
	 *
	 * The collection bound to this site's own knowledge base is flagged
	 * (`is_site_kb`) and carries the post types kb-sync indexes into it, so the
	 * form can offer a per-post-type grounding filter (`grounding[id].type`).
	 * Other collections are unconstrained toggles (`post_types` empty).
	 *
	 * @return array<int, array{id: string, name: string, is_site_kb: bool, post_types: array<int, array{slug: string, label: string}>}>|\WP_Error
	 *         The collections, or the gateway WP_Error when the fetch fails.
	 */
	public static function collections() {
		$result = AgentsLib::instance()->catalog()->collections();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// The gateway returns the list under `collections` (not `data`).
		$rows       = isset( $result['collections'] ) && is_array( $result['collections'] ) ? $result['collections'] : array();
		$site_kb_id = self::site_kb_collection_id();
		$post_types = self::indexed_post_types();
		$out        = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'] ) ) {
				continue;
			}
			$id           = (string) $row['id'];
			$is_site_kb   = ( '' !== $site_kb_id && $id === $site_kb_id );
			$collection_n = isset( $row['name'] ) ? (string) $row['name'] : $id;
			$out[]        = array(
				'id'         => $id,
				'name'       => $is_site_kb
					? sprintf(
						/* translators: %s: knowledge-base collection name */
						__( "This site's knowledgebase (%s)", 'power-coworker' ),
						$collection_n
					)
					: $collection_n,
				'is_site_kb' => $is_site_kb,
				'post_types' => $is_site_kb ? $post_types : array(),
			);
		}

		return $out;
	}

	/**
	 * Resolve the collection ID bound to this site's knowledge base.
	 *
	 * @return string Collection ID, or empty string when the site is unbound.
	 */
	private static function site_kb_collection_id(): string {
		$binding = get_option( self::KB_BINDING_OPTION, array() );
		if ( is_array( $binding ) && isset( $binding['collection_id'] ) ) {
			return (string) $binding['collection_id'];
		}

		return '';
	}

	/**
	 * Resolve the post types kb-sync indexes, with human-readable labels.
	 *
	 * @return array<int, array{slug: string, label: string}>
	 */
	private static function indexed_post_types(): array {
		/*
		 * Filter kb-sync applies to resolve the post types it indexes. Applied here
		 * with the same default so the grounding UI can offer per-post-type filters
		 * without depending on the kb-sync package. Documented in the kb-sync package
		 * (WPE\AI\KnowledgeBase\Sync\PostQuery).
		 */
		$slugs = (array) apply_filters( 'wpe/knowledgebase/indexed_post_types', self::KB_DEFAULT_POST_TYPES );
		$out   = array();
		foreach ( $slugs as $slug ) {
			$slug = (string) $slug;
			if ( '' === $slug ) {
				continue;
			}
			$object = get_post_type_object( $slug );
			$out[]  = array(
				'slug'  => $slug,
				'label' => ( $object && isset( $object->labels->name ) ) ? (string) $object->labels->name : $slug,
			);
		}

		return $out;
	}
}
