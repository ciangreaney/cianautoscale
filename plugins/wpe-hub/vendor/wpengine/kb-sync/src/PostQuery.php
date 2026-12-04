<?php
/**
 * Enumerates the WordPress content eligible for Knowledge Base indexing.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Post;
use WP_Query;

/**
 * Resolves which post types and posts should be indexed.
 *
 * The selection is driven entirely by the public filter contract so consumers
 * (and other plugins) can opt content in or out without touching this library.
 *
 * @since 0.1.0
 */
class PostQuery {

	/**
	 * Default post types indexed when no filter narrows the set.
	 *
	 * Consumers (chatbot, Coworker) register on {@see self::indexable_post_types()}
	 * to declare scope; kb-sync indexes nothing until one does.
	 *
	 * @var string[]
	 */
	const DEFAULT_POST_TYPES = array();

	/**
	 * The post statuses considered indexable.
	 *
	 * @var string
	 */
	const INDEXABLE_STATUS = 'publish';

	/**
	 * Resolve the post types to index.
	 *
	 * Filtered via `wpe/knowledgebase/indexed_post_types`; defaults to an empty
	 * list. The result is normalised to a unique list of non-empty strings.
	 *
	 * @return string[] Post type slugs.
	 */
	public function indexable_post_types(): array {
		/**
		 * Filters the post types indexed into the Knowledge Base.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $post_types Post type slugs. Defaults to none.
		 */
		$types = (array) apply_filters( 'wpe/knowledgebase/indexed_post_types', self::DEFAULT_POST_TYPES );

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
	 * Decide whether a single post should be indexed.
	 *
	 * Base eligibility (published, not password-protected) can be overridden by
	 * the `wpe/knowledgebase/should_index` filter — returning false skips the
	 * item; returning true can force-include it.
	 *
	 * @param int     $post_id The post ID.
	 * @param WP_Post $post    The post object.
	 *
	 * @return bool Whether to index the post.
	 */
	public function should_index( int $post_id, WP_Post $post ): bool {
		$eligible = self::INDEXABLE_STATUS === $post->post_status && '' === (string) $post->post_password;

		/**
		 * Filters whether a single post should be indexed.
		 *
		 * @since 0.1.0
		 *
		 * @param bool    $eligible Whether the post is eligible by default.
		 * @param int     $post_id  The post ID.
		 * @param WP_Post $post     The post object.
		 */
		return (bool) apply_filters( 'wpe/knowledgebase/should_index', $eligible, $post_id, $post );
	}

	/**
	 * Fetch a page of indexable post IDs for the given post types.
	 *
	 * Uses a lightweight ID-only query with pagination and no row counting so it
	 * scales to large sites (PHP-49).
	 *
	 * @param string[] $post_types Post type slugs.
	 * @param int      $page       1-based page number.
	 * @param int      $per_page   Page size.
	 *
	 * @return int[] Post IDs.
	 */
	public function get_ids( array $post_types, int $page, int $per_page ): array {
		if ( empty( $post_types ) ) {
			return array();
		}

		$query = new WP_Query(
			array(
				'post_type'              => array_values( $post_types ),
				'post_status'            => self::INDEXABLE_STATUS,
				'has_password'           => false,
				'posts_per_page'         => max( 1, $per_page ),
				'paged'                  => max( 1, $page ),
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return array_map( 'intval', $query->posts );
	}

	/**
	 * Approximate the total number of indexable posts for the given post types.
	 *
	 * Uses published counts as a progress denominator; password-protected posts
	 * are a negligible over-count for a progress bar.
	 *
	 * @param string[] $post_types Post type slugs.
	 *
	 * @return int Total published posts across the given types.
	 */
	public function count( array $post_types ): int {
		$total = 0;

		foreach ( $post_types as $post_type ) {
			$counts = wp_count_posts( $post_type );

			if ( isset( $counts->{self::INDEXABLE_STATUS} ) ) {
				$total += (int) $counts->{self::INDEXABLE_STATUS};
			}
		}

		return $total;
	}
}
