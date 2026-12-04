<?php
/**
 * Parses Knowledge Base sync trigger targets into a normalised plan.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a raw trigger target (`true`, an array of post-type slugs, or an array
 * of post IDs) into a sync plan, and sanitises post-type slug lists. Split out
 * of {@see SyncEngine} so the engine stays focused on running batches.
 *
 * @since 0.1.0
 */
class TargetParser {

	/**
	 * Post enumerator (provides the indexable post-type list).
	 *
	 * @var PostQuery
	 */
	private $query;

	/**
	 * Constructor.
	 *
	 * @param PostQuery $query Post enumerator.
	 */
	public function __construct( PostQuery $query ) {
		$this->query = $query;
	}

	/**
	 * Normalise a trigger target into a sync plan.
	 *
	 * @param mixed $target The trigger target.
	 *
	 * @return array{mode: string, post_types: string[], ids: int[]}|null Plan, or null for a no-op.
	 */
	public function normalize( $target ): ?array {
		if ( true === $target ) {
			return array(
				'mode'       => 'all',
				'post_types' => $this->query->indexable_post_types(),
				'ids'        => array(),
			);
		}

		if ( ! is_array( $target ) || empty( $target ) ) {
			return null;
		}

		if ( $this->is_int_list( $target ) ) {
			return array(
				'mode'       => 'ids',
				'post_types' => array(),
				'ids'        => array_map( 'intval', $target ),
			);
		}

		$types = $this->sanitize_types( $target );

		if ( empty( $types ) ) {
			return null;
		}

		return array(
			'mode'       => 'types',
			'post_types' => $types,
			'ids'        => array(),
		);
	}

	/**
	 * Sanitise an array of post-type slugs.
	 *
	 * @param array<int, mixed> $types Raw post-type values.
	 *
	 * @return string[] Unique, non-empty slugs.
	 */
	public function sanitize_types( array $types ): array {
		$clean = array();

		foreach ( $types as $type ) {
			$slug = sanitize_key( (string) $type );

			if ( '' !== $slug ) {
				$clean[] = $slug;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Whether an array is a non-empty list of integer-like values.
	 *
	 * @param array<int|string, mixed> $values Candidate values.
	 *
	 * @return bool
	 */
	private function is_int_list( array $values ): bool {
		foreach ( $values as $value ) {
			if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
				return false;
			}
		}

		return true;
	}
}
