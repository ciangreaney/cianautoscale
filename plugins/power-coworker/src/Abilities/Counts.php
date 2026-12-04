<?php
/**
 * At a Glance snapshot for WP Agent.
 *
 * The wp-admin dashboard widget is how a logged-in user orients: how much
 * content exists, in which statuses, and whether comments need moderation.
 * This group registers that snapshot. Inspecting or editing a slice is
 * list-<type> (which now returns an exact total); this ability is not a
 * work queue.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

use WPE\AI\Coworker\AbstractAbilityGroup;

defined( 'ABSPATH' ) || exit;

/**
 * Class Counts
 *
 * Provides the At a Glance ability: per-status content counts and comment totals.
 */
class Counts extends AbstractAbilityGroup {

	/**
	 * Reported scope when the count covers every author's items.
	 *
	 * @var string
	 */
	const SCOPE_ALL_AUTHORS = 'all_authors';

	/**
	 * Reported scope when the caller's capabilities limit the count to items
	 * they authored themselves.
	 *
	 * @var string
	 */
	const SCOPE_CURRENT_USER = 'current_user_only';

	/**
	 * Post type whose statuses are mostly inherit — excluded from the snapshot,
	 * matching the post CRUD abilities.
	 *
	 * @var string
	 */
	const SKIP_POST_TYPE = 'attachment';

	/**
	 * Statuses that are not editorial views in wp-admin list tables.
	 *
	 * @var string[]
	 */
	const SKIP_STATUSES = array( 'auto-draft', 'inherit' );

	/**
	 * Register the At a Glance ability.
	 *
	 * @since 0.6.0
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! $this->is_abilities_api_available() ) {
			return;
		}

		$this->register_ability(
			'power-coworker/get-at-a-glance',
			array(
				'label'               => __( 'At a Glance', 'power-coworker' ),
				'description'         => __( 'Site content snapshot by post type and status, plus comments awaiting moderation. Use to orient. To inspect or edit matching items, use list-<type>.', 'power-coworker' ),
				'category'            => 'wordpress-content',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => (object) array(),
					// No-argument ability: it is readonly/idempotent, so the
					// Abilities API runs it over GET with no `input` query param,
					// which arrives as null. Without a default, core validates null
					// against `type: object` and fails. See src/ServerAbilities.php.
					'default'    => (object) array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'content'  => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'comments' => array( 'type' => 'object' ),
					),
				),
				'execute_callback'    => array( $this, 'get_at_a_glance' ),
				'permission_callback' => 'is_user_logged_in',
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Build the At a Glance snapshot for the current user.
	 *
	 * @since 0.6.0
	 *
	 * @return array<string, mixed> Content rows, and comments when the caller may see them.
	 */
	public function get_at_a_glance(): array {
		$payload = array(
			'content' => $this->content_snapshot(),
		);

		$comments = $this->comment_snapshot();
		if ( null !== $comments ) {
			$payload['comments'] = $comments;
		}

		return $payload;
	}

	/**
	 * Per-status counts for every public post type the caller can read.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function content_snapshot(): array {
		$rows = array();
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $post_type ) {
			$post_type = sanitize_key( (string) $post_type );
			if ( self::SKIP_POST_TYPE === $post_type ) {
				continue;
			}

			$type_object = get_post_type_object( $post_type );
			if ( ! $type_object instanceof \WP_Post_Type ) {
				continue;
			}
			if ( ! current_user_can( $type_object->cap->read ) ) {
				continue;
			}

			foreach ( $this->count_type( $type_object ) as $row ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Count each visible status for one post type.
	 *
	 * Statuses the caller cannot see are omitted, not errored — this is a
	 * snapshot, not a single-status lookup.
	 *
	 * @param \WP_Post_Type $type_object Post type being counted.
	 * @return array<int, array<string, mixed>>
	 */
	private function count_type( \WP_Post_Type $type_object ): array {
		$rows = array();
		foreach ( (array) wp_count_posts( $type_object->name ) as $status => $tally ) {
			$status = sanitize_key( (string) $status );
			if ( '' === $status || in_array( $status, self::SKIP_STATUSES, true ) ) {
				continue;
			}

			$scope = $this->resolve_scope( $type_object, $status );
			if ( is_wp_error( $scope ) ) {
				continue;
			}

			$count = self::SCOPE_CURRENT_USER === $scope
				? $this->count_own( $type_object->name, $status )
				: (int) $tally;

			$rows[] = array(
				'post_type' => $type_object->name,
				'status'    => $status,
				'count'     => $count,
				'scope'     => $scope,
			);
		}

		return $rows;
	}

	/**
	 * Comment totals when the caller can moderate or edit posts.
	 *
	 * @return array{total: int, moderated: int}|null
	 */
	private function comment_snapshot(): ?array {
		if ( ! current_user_can( 'moderate_comments' ) && ! current_user_can( 'edit_posts' ) ) {
			return null;
		}

		$counts = wp_count_comments();

		return array(
			'total'     => (int) ( $counts->total_comments ?? 0 ),
			'moderated' => (int) ( $counts->moderated ?? 0 ),
		);
	}

	/**
	 * Decide how much of a status the current user is allowed to have counted.
	 *
	 * A public status is visible to anyone who can read the post type. Any other
	 * status is editorial: edit_posts to see it at all, edit_others_posts for
	 * every author's items, and read_private_posts additionally for private.
	 *
	 * @param \WP_Post_Type $type_object Post type being counted.
	 * @param string        $status      Post status being counted.
	 * @return string|\WP_Error One of the SCOPE_* constants, or WP_Error when the
	 *                          status is not countable by the current user.
	 */
	private function resolve_scope( \WP_Post_Type $type_object, string $status ) {
		$status_object = get_post_status_object( $status );
		if ( isset( $status_object->public ) && $status_object->public ) {
			return self::SCOPE_ALL_AUTHORS;
		}

		$cap = $type_object->cap;
		if ( ! current_user_can( $cap->edit_posts ) ) {
			return new \WP_Error(
				'cannot_count_status',
				__( 'You do not have permission to count items in that status.', 'power-coworker' ),
				array(
					'post_type' => $type_object->name,
					'status'    => $status,
				)
			);
		}

		$sees_other_authors = current_user_can( $cap->edit_others_posts );
		if ( isset( $status_object->private ) && $status_object->private ) {
			$sees_other_authors = $sees_other_authors && current_user_can( $cap->read_private_posts );
		}

		return $sees_other_authors ? self::SCOPE_ALL_AUTHORS : self::SCOPE_CURRENT_USER;
	}

	/**
	 * Count only the current user's own items in a status.
	 *
	 * `found_posts` is the exact total, so no_found_rows must stay false
	 * (PHP-49's usual `true` would throw away the number we are asking for).
	 *
	 * @param string $post_type Post type being counted.
	 * @param string $status    Post status being counted.
	 * @return int Number of the current user's items in that status.
	 */
	private function count_own( string $post_type, string $status ): int {
		$query = new \WP_Query(
			array(
				'post_type'              => $post_type,
				'post_status'            => $status,
				'author'                 => get_current_user_id(),
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => false,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return (int) $query->found_posts;
	}
}
