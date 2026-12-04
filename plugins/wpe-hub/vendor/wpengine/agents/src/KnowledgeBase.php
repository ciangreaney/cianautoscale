<?php
/**
 * Knowledge-base grounding configuration for an agent.
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the `knowledge_base` tools[] entries for an agent: the set of
 * knowledge-base collections the agent may retrieve from, each with a
 * caller-chosen tool name and an optional per-collection search-filter
 * ceiling.
 *
 * The wire shape is a list of tagged tools[] entries, each naming its
 * resolved search tool, identifying its collection, and carrying an optional
 * `SearchFilters` ceiling (`null` means the collection is unconstrained):
 *
 * ```json
 * [
 *   { "type": "knowledge_base", "name": "search_marketing", "collection_id": "col_marketing", "filters": null },
 *   { "type": "knowledge_base", "name": "search_docs", "collection_id": "col_docs", "filters": { "type": ["page"], "language": ["en"] } }
 * ]
 * ```
 *
 * `name` must be unique within the agent's `tools[]` array (across every
 * entry, regardless of type) — the gateway never derives a tool name on the
 * caller's behalf.
 *
 * A SearchFilters ceiling is expressed as an associative array with any of the
 * keys `type`, `uri`, `language` (each a list of strings) and `metadata` (a map
 * of string to list of strings). Empty arrays are dropped so an all-empty
 * filter serialises as `null` (unconstrained) rather than an empty object.
 *
 * These entries are folded into an agent's `tools[]` array alongside any
 * client tools (see {@see AgentManager::update()}); there is no separate
 * top-level `grounding` field on the wire.
 *
 * @since 0.1.0
 */
class KnowledgeBase {

	/**
	 * Recognised SearchFilters list keys (value is a list of strings).
	 *
	 * @var string[]
	 */
	const LIST_FILTER_KEYS = array( 'type', 'uri', 'language' );

	/**
	 * The tools[] entry discriminator tag for a knowledge-base grounding entry.
	 *
	 * @var string
	 */
	const TOOL_TYPE = 'knowledge_base';

	/**
	 * Tools[]-shaped knowledge_base entries, keyed by collection ID for
	 * replace-on-add semantics; re-keyed to a plain list on export.
	 *
	 * @var array<string, array{name: string, collection_id: string, filters: array<string, mixed>|null}>
	 */
	private $entries = array();

	/**
	 * Add (or replace) a collection's grounding entry.
	 *
	 * @param string                    $collection_id Collection ID to ground against.
	 * @param string                    $name          Unique wire name for the resolved search tool. Must be unique across the agent's entire tools[] array.
	 * @param array<string, mixed>|null $filters       Optional SearchFilters ceiling. Null (default) leaves the collection unconstrained.
	 *
	 * @return self Fluent handle.
	 */
	public function add( string $collection_id, string $name, ?array $filters = null ): self {
		if ( null === $filters ) {
			$this->entries[ $collection_id ] = array(
				'name'          => $name,
				'collection_id' => $collection_id,
				'filters'       => null,
			);

			return $this;
		}

		// An all-empty filter normalises to an empty array; store null so the
		// entry serialises as unconstrained (`null`) rather than `{}`.
		$normalised = $this->normalise_filters( $filters );

		$this->entries[ $collection_id ] = array(
			'name'          => $name,
			'collection_id' => $collection_id,
			'filters'       => array() === $normalised ? null : $normalised,
		);

		return $this;
	}

	/**
	 * Build a KnowledgeBase from a flat list of collection IDs, each
	 * unconstrained and named after its collection ID.
	 *
	 * Convenience for the common "ground against these collections with no
	 * filter ceiling" case. Call {@see add()} directly for a descriptive tool
	 * name.
	 *
	 * @param string[] $collection_ids Collection IDs.
	 *
	 * @return self New instance.
	 */
	public static function from_collection_ids( array $collection_ids ): self {
		$knowledge_base = new self();

		foreach ( $collection_ids as $collection_id ) {
			$knowledge_base->add( (string) $collection_id, (string) $collection_id );
		}

		return $knowledge_base;
	}

	/**
	 * Whether any collection has been added.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->entries;
	}

	/**
	 * Export the entries as a list of tools[]-shaped knowledge_base objects,
	 * in the order they were added.
	 *
	 * @return array<int, array{type: string, name: string, collection_id: string, filters: array<string, mixed>|null}>
	 */
	public function to_array(): array {
		return array_values(
			array_map(
				static function ( array $entry ): array {
					return array(
						'type'          => self::TOOL_TYPE,
						'name'          => $entry['name'],
						'collection_id' => $entry['collection_id'],
						'filters'       => $entry['filters'],
					);
				},
				$this->entries
			)
		);
	}

	/**
	 * Drop empty entries from a SearchFilters array so a wholly empty filter
	 * becomes an empty array (callers treat that as "unconstrained").
	 *
	 * @param array<string, mixed> $filters Raw SearchFilters input.
	 *
	 * @return array<string, mixed> Normalised filters (possibly empty).
	 */
	private function normalise_filters( array $filters ): array {
		$out = array();

		foreach ( self::LIST_FILTER_KEYS as $key ) {
			if ( ! empty( $filters[ $key ] ) && is_array( $filters[ $key ] ) ) {
				$out[ $key ] = array_values( $filters[ $key ] );
			}
		}

		if ( ! empty( $filters['metadata'] ) && is_array( $filters['metadata'] ) ) {
			$metadata = array();
			foreach ( $filters['metadata'] as $meta_key => $meta_values ) {
				// SearchFilters metadata is a map of string to list of strings;
				// coerce each value to a reindexed list and drop empties so the
				// wire shape matches the documented contract.
				if ( ! empty( $meta_values ) && is_array( $meta_values ) ) {
					$metadata[ (string) $meta_key ] = array_values( $meta_values );
				}
			}

			if ( array() !== $metadata ) {
				$out['metadata'] = $metadata;
			}
		}

		return $out;
	}
}
