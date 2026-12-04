<?php
/**
 * CRUD abilities for REST-enabled WordPress post types.
 *
 * Registers list / get / create / update / delete abilities for every post type
 * that exposes a REST controller (show_in_rest = true), excluding the built-in
 * attachment type which has its own dedicated controller.
 *
 * Only registered on WordPress < 7.2-beta1. WordPress 7.2 likely ships native post
 * abilities; this group is gated by the power_coworker_abilities_posts_enabled
 * filter in DefaultAbilities::register().
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

use WPE\AI\Coworker\AbstractAbilityGroup;

defined( 'ABSPATH' ) || exit;

/**
 * Class Posts
 *
 * Provides CRUD abilities for REST-enabled post types.
 */
class Posts extends AbstractAbilityGroup {

	/**
	 * Register CRUD abilities for every qualifying post type.
	 *
	 * Only registers abilities for public post types that expose a REST
	 * controller. Internal WordPress post types (templates, font families,
	 * navigation, global styles, etc.) are intentionally excluded — they are
	 * not content that site administrators would expect an AI to manage via
	 * a general-purpose CRUD interface.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! $this->is_abilities_api_available() ) {
			return;
		}

		$post_types = \get_post_types(
			array(
				'show_in_rest' => true,
				'public'       => true,
			),
			'objects'
		);

		foreach ( $post_types as $post_type ) {
			if ( 'attachment' === $post_type->name ) {
				continue;
			}

			$this->register_post_type_abilities( $post_type );
		}
	}

	/**
	 * Register all five CRUD abilities for a single post type.
	 *
	 * @param \WP_Post_Type $post_type The post type object.
	 * @return void
	 */
	private function register_post_type_abilities( \WP_Post_Type $post_type ): void {
		$rest_base      = ! empty( $post_type->rest_base ) ? $post_type->rest_base : $post_type->name;
		$rest_namespace = ! empty( $post_type->rest_namespace ) ? $post_type->rest_namespace : 'wp/v2';
		$label          = $post_type->labels->name ?? $post_type->name;
		$sing_label     = $post_type->labels->singular_name ?? $post_type->name;
		$endpoint       = '/' . $rest_namespace . '/' . $rest_base;
		$cap            = $post_type->cap;

		// Ability names accept only lowercase alphanumerics, dashes and the
		// forward slash (per wp_register_ability), so a post type whose
		// rest_base/name carries an underscore or uppercase must be slugified
		// or every CRUD ability for that type silently fails to register.
		$id_slug = $this->ability_slug( $rest_base );
		if ( '' === $id_slug ) {
			return;
		}

		$this->register_list_ability( $id_slug, $label, $endpoint, $cap );
		$this->register_get_ability( $id_slug, $sing_label, $endpoint, $cap );
		$this->register_create_ability( $id_slug, $sing_label, $endpoint, $cap, $post_type );
		$this->register_update_ability( $id_slug, $sing_label, $endpoint, $cap, $post_type );
		$this->register_delete_ability( $id_slug, $sing_label, $endpoint, $cap );
	}

	/**
	 * Slugify a REST base into the lowercase-alphanumeric-and-dash form that
	 * wp_register_ability() accepts for the ability-name slug segment.
	 *
	 * @param string $rest_base The post type's REST base (may contain underscores/uppercase).
	 * @return string A `[a-z0-9-]` slug, or '' when none can be formed.
	 */
	private function ability_slug( string $rest_base ): string {
		$slug = (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $rest_base ) );

		return trim( $slug, '-' );
	}

	/**
	 * Register the list (collection GET) ability.
	 *
	 * @param string    $id_slug   The slugified ability-name segment for the post type.
	 * @param string    $label     The plural label.
	 * @param string    $endpoint  The REST endpoint path.
	 * @param \stdClass $cap       The post type capability object.
	 * @return void
	 */
	private function register_list_ability( string $id_slug, string $label, string $endpoint, \stdClass $cap ): void {
		$this->register_ability(
			'power-coworker/list-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: plural post type label */
					__( 'List %s', 'power-coworker' ),
					$label
				),
				'description'         => sprintf(
					/* translators: 1: plural post type label, 2: comma-separated default field list, 3: maximum response size in bytes, 4: get-ability slug for this post type */
					__( 'List %1$s. total is the exact match count. Results are paginated (default 10 per page, maximum 100): request successive pages until a page returns fewer items than per_page. Each item is trimmed to %2$s by default — the body (content), custom fields (acf) and HAL links (_links) are omitted to keep the response small. Listing is a summary: use get-%4$s for one full record. Name those fields in _fields only when every item on the page needs them. A response over %3$d bytes is refused rather than truncated: fetch bodies with get-%4$s, or lower per_page / narrow _fields and retry.', 'power-coworker' ),
					$label,
					implode( ', ', PostListProjection::DEFAULT_FIELDS ),
					PostListProjection::MAX_RESPONSE_BYTES,
					$id_slug
				),
				'category'            => 'wordpress-content',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'_fields'  => array(
							'type'        => 'string',
							'description' => sprintf(
								/* translators: 1: comma-separated default field list, 2: get-ability slug for this post type */
								__( 'Comma-separated list of fields to return for each item, e.g. "id,title" or "id,title,content". Default: %1$s. Naming a field here replaces the default entirely, so include everything you want. Prefer get-%2$s for one post body or ACF record; add content, acf, or _links here only when you need them on every item. Asking for content or acf across a large page can exceed the response limit; lower per_page or use get-%2$s instead.', 'power-coworker' ),
								implode( ',', PostListProjection::DEFAULT_FIELDS ),
								$id_slug
							),
						),
						'page'     => array(
							'type'        => 'integer',
							'description' => __( 'Which page of results to return (starts at 1). Default 1.', 'power-coworker' ),
						),
						'per_page' => array(
							'type'        => 'integer',
							'description' => __( 'Number of results per page. Default 10, minimum 1, maximum 100 (values above 100 are rejected). This endpoint is always paginated; iterate the page parameter to read more.', 'power-coworker' ),
						),
						'search'   => array(
							'type'        => 'string',
							'description' => __( 'Search string to filter results by title or content. Default: no search filter.', 'power-coworker' ),
						),
						'status'   => array(
							'type'        => 'string',
							'description' => __( 'Filter by post status (e.g. publish, draft, pending, private, any). Default: publish. Statuses other than publish require the caller to have permission to read them.', 'power-coworker' ),
						),
						'author'   => array(
							'type'        => 'integer',
							'description' => __( 'Filter by author user ID. Default: no author filter (all authors).', 'power-coworker' ),
						),
						'orderby'  => array(
							'type'        => 'string',
							'description' => __( 'Sort field: date, title, id, modified, relevance. Default: date.', 'power-coworker' ),
						),
						'order'    => array(
							'type'        => 'string',
							'description' => __( 'Sort direction: asc or desc. Default: desc.', 'power-coworker' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'items'       => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'total'       => array( 'type' => 'integer' ),
						'total_pages' => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => function ( $input ) use ( $endpoint ) {
					return $this->execute_list_request( $endpoint, (array) $input );
				},
				'permission_callback' => function () use ( $cap ) {
					return current_user_can( $cap->read );
				},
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
	 * Register the single-item GET ability.
	 *
	 * @param string    $id_slug   The slugified ability-name segment for the post type.
	 * @param string    $label     The singular label.
	 * @param string    $endpoint  The REST endpoint path.
	 * @param \stdClass $cap       The post type capability object.
	 * @return void
	 */
	private function register_get_ability( string $id_slug, string $label, string $endpoint, \stdClass $cap ): void {
		$this->register_ability(
			'power-coworker/get-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: singular post type label */
					__( 'Get %s', 'power-coworker' ),
					$label
				),
				'description'         => sprintf(
					/* translators: %s: singular post type label */
					__( 'Retrieve a single %s by its numeric ID, returning its full record from the WordPress REST API. Use the list ability first if you do not already know the ID.', 'power-coworker' ),
					$label
				),
				'category'            => 'wordpress-content',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array(
							'type'        => 'integer',
							'description' => __( 'The post ID to retrieve.', 'power-coworker' ),
						),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => function ( $input ) use ( $endpoint ) {
					$input = (array) $input;
					$id    = isset( $input['id'] ) ? (int) $input['id'] : 0;
					return $this->execute_rest_request( 'GET', $endpoint, $input, $id );
				},
				'permission_callback' => function () use ( $cap ) {
					return current_user_can( $cap->read );
				},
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
	 * Register the create (POST) ability.
	 *
	 * @param string        $id_slug   The slugified ability-name segment for the post type.
	 * @param string        $label     The singular label.
	 * @param string        $endpoint  The REST endpoint path.
	 * @param \stdClass     $cap       The post type capability object.
	 * @param \WP_Post_Type $post_type The post type object.
	 * @return void
	 */
	private function register_create_ability( string $id_slug, string $label, string $endpoint, \stdClass $cap, \WP_Post_Type $post_type ): void {
		$this->register_ability(
			'power-coworker/create-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: singular post type label */
					__( 'Create %s', 'power-coworker' ),
					$label
				),
				'description'         => sprintf(
					/* translators: %s: singular post type label */
					__( 'Create a new %s via the WordPress REST API and return the created record. Only the fields you provide are set; anything omitted uses WordPress defaults. If you do not set status, the item is created as a draft (not published). Supports core fields plus registered meta and ACF values when exposed on this site.', 'power-coworker' ),
					$label
				),
				'category'            => 'wordpress-content',
				'input_schema'        => $this->write_schema( $post_type, 'create' ),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => function ( $input ) use ( $endpoint ) {
					return $this->execute_rest_request( 'POST', $endpoint, (array) $input );
				},
				'permission_callback' => function () use ( $cap ) {
					return current_user_can( $cap->create_posts );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the update (PUT/PATCH) ability.
	 *
	 * @param string        $id_slug   The slugified ability-name segment for the post type.
	 * @param string        $label     The singular label.
	 * @param string        $endpoint  The REST endpoint path.
	 * @param \stdClass     $cap       The post type capability object.
	 * @param \WP_Post_Type $post_type The post type object.
	 * @return void
	 */
	private function register_update_ability( string $id_slug, string $label, string $endpoint, \stdClass $cap, \WP_Post_Type $post_type ): void {
		$this->register_ability(
			'power-coworker/update-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: singular post type label */
					__( 'Update %s', 'power-coworker' ),
					$label
				),
				'description'         => sprintf(
					/* translators: %s: singular post type label */
					__( 'Update an existing %s (identified by its numeric ID) via the WordPress REST API, returning the updated record. This is a partial update: only the fields you provide are changed, and any field you omit is left untouched. Supports core fields plus registered meta and ACF values when exposed on this site.', 'power-coworker' ),
					$label
				),
				'category'            => 'wordpress-content',
				'input_schema'        => $this->write_schema( $post_type, 'update' ),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => function ( $input ) use ( $endpoint ) {
					$input = (array) $input;
					$id    = isset( $input['id'] ) ? (int) $input['id'] : 0;
					return $this->execute_rest_request( 'PATCH', $endpoint, $input, $id );
				},
				'permission_callback' => function () use ( $cap ) {
					return current_user_can( $cap->edit_posts );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the delete ability.
	 *
	 * @param string    $id_slug   The slugified ability-name segment for the post type.
	 * @param string    $label     The singular label.
	 * @param string    $endpoint  The REST endpoint path.
	 * @param \stdClass $cap       The post type capability object.
	 * @return void
	 */
	private function register_delete_ability( string $id_slug, string $label, string $endpoint, \stdClass $cap ): void {
		$this->register_ability(
			'power-coworker/delete-' . $id_slug,
			array(
				'label'               => sprintf(
					/* translators: %s: singular post type label */
					__( 'Delete %s', 'power-coworker' ),
					$label
				),
				'description'         => sprintf(
					/* translators: %s: singular post type label */
					__( 'Delete a %s by its numeric ID via the WordPress REST API. By default the item is moved to the trash (and can be restored); pass force=true to permanently delete it. Returns the trashed or deleted record.', 'power-coworker' ),
					$label
				),
				'category'            => 'wordpress-content',
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id'    => array(
							'type'        => 'integer',
							'description' => __( 'The ID of the post to delete.', 'power-coworker' ),
						),
						'force' => array(
							'type'        => 'boolean',
							'description' => __( 'When true, permanently deletes the post instead of moving it to trash.', 'power-coworker' ),
						),
					),
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => function ( $input ) use ( $endpoint ) {
					$input = (array) $input;
					$id    = isset( $input['id'] ) ? (int) $input['id'] : 0;
					return $this->execute_rest_request( 'DELETE', $endpoint, $input, $id );
				},
				'permission_callback' => function () use ( $cap ) {
					return current_user_can( $cap->delete_posts );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Dispatch a list request under the projection rules.
	 *
	 * Resolves the effective `_fields` (the caller's, or the lean default when
	 * they gave none) before dispatch so the endpoint never assembles fields
	 * nobody asked for, then shapes the items on the collection envelope.
	 *
	 * @param string               $endpoint The REST endpoint path.
	 * @param array<string, mixed> $input    Raw ability input.
	 * @return array{items: array, total: int, total_pages: int}|\WP_Error
	 */
	private function execute_list_request( string $endpoint, array $input ) {
		$projection = new PostListProjection();
		$fields     = $projection->effective_fields( $input );

		$input[ PostListProjection::REQUEST_KEY ] = $fields;

		$result = $this->execute_collection_request( $endpoint, $input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$shaped = $projection->shape( $result['items'], $fields );
		if ( is_wp_error( $shaped ) ) {
			return $shaped;
		}

		$result['items'] = $shaped;

		return $result;
	}

	/**
	 * Shared input schema for create and update operations.
	 *
	 * Built-in post and page types get REST-aligned schemas (meta, ACF, featured
	 * image, etc.) so write abilities match what list/get return. Other public
	 * post types keep the minimal core-field schema until extended individually.
	 *
	 * @param \WP_Post_Type $post_type Post type object.
	 * @param string        $action    Either `create` or `update`.
	 * @return array JSON Schema object for write operations.
	 */
	private function write_schema( \WP_Post_Type $post_type, string $action ): array {
		if ( in_array( $post_type->name, array( 'post', 'page' ), true ) ) {
			return ( new PostWriteSchemaBuilder() )->build( $post_type, $action );
		}

		return $this->minimal_write_schema( $action );
	}

	/**
	 * Minimal write schema for post types not yet extended (core columns only).
	 *
	 * @param string $action Either `create` or `update`.
	 * @return array JSON Schema object for write operations.
	 */
	private function minimal_write_schema( string $action ): array {
		$schema = array(
			'type'       => 'object',
			'properties' => array(
				'title'   => array(
					'type'        => 'string',
					'description' => __( 'The title of the post.', 'power-coworker' ),
				),
				'content' => array(
					'type'        => 'string',
					'description' => __( 'The content/body of the post (HTML or blocks).', 'power-coworker' ),
				),
				'excerpt' => array(
					'type'        => 'string',
					'description' => __( 'A short excerpt or summary.', 'power-coworker' ),
				),
				'status'  => array(
					'type'        => 'string',
					'description' => __( 'Post status: publish, draft, pending, private, or future. When creating and omitted, WordPress defaults to draft; when updating, an omitted value leaves the current status unchanged. Use publish to make content publicly visible.', 'power-coworker' ),
				),
				'slug'    => array(
					'type'        => 'string',
					'description' => __( 'URL-friendly slug for the post.', 'power-coworker' ),
				),
			),
		);

		if ( 'update' === $action ) {
			$schema['required']         = array( 'id' );
			$schema['properties']['id'] = array(
				'type'        => 'integer',
				'description' => __( 'The ID of the post to update.', 'power-coworker' ),
			);
		}

		return $schema;
	}
}
