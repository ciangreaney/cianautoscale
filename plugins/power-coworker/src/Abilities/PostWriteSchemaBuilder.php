<?php
/**
 * Builds create/update input schemas for Coworker post-type CRUD abilities.
 *
 * Extends the original five core post columns with REST-registered meta, ACF
 * fields exposed via REST, and other post-type supports (featured image, author,
 * hierarchy) so write abilities match what list/get return.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostWriteSchemaBuilder
 */
class PostWriteSchemaBuilder {

	/**
	 * Build the input schema for a create or update ability.
	 *
	 * @param \WP_Post_Type $post_type Post type object.
	 * @param string        $action    Either `create` or `update`.
	 * @return array JSON Schema object.
	 */
	public function build( \WP_Post_Type $post_type, string $action ): array {
		$properties = $this->base_properties( $post_type );

		if ( 'update' === $action ) {
			$properties['id'] = array(
				'type'        => 'integer',
				'description' => __( 'The ID of the post to update.', 'power-coworker' ),
			);
		}

		$meta = $this->meta_property( $post_type->name );
		if ( null !== $meta ) {
			$properties['meta'] = $meta;
		}

		$acf = $this->acf_property( $post_type->name );
		if ( null !== $acf ) {
			$properties['acf'] = $acf;
		}

		$schema = array(
			'type'       => 'object',
			'properties' => $properties,
		);

		if ( 'update' === $action ) {
			$schema['required'] = array( 'id' );
		}

		/**
		 * Filter the write input schema for a Coworker post-type ability.
		 *
		 * @param array         $schema    JSON Schema object.
		 * @param \WP_Post_Type $post_type Post type object.
		 * @param string        $action    `create` or `update`.
		 */
		return apply_filters( 'power_coworker_post_write_schema', $schema, $post_type, $action );
	}

	/**
	 * Core post fields and post-type-specific REST write params.
	 *
	 * @param \WP_Post_Type $post_type Post type object.
	 * @return array<string, array> Schema properties keyed by parameter name.
	 */
	private function base_properties( \WP_Post_Type $post_type ): array {
		$properties = array(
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
		);

		if ( post_type_supports( $post_type->name, 'thumbnail' ) ) {
			$properties['featured_media'] = array(
				'type'        => 'integer',
				'description' => __( 'Attachment ID for the featured image. Use 0 to remove.', 'power-coworker' ),
			);
		}

		if ( post_type_supports( $post_type->name, 'author' ) ) {
			$properties['author'] = array(
				'type'        => 'integer',
				'description' => __( 'User ID of the post author.', 'power-coworker' ),
			);
		}

		if ( $post_type->hierarchical ) {
			$properties['parent'] = array(
				'type'        => 'integer',
				'description' => __( 'Parent post ID for hierarchical post types.', 'power-coworker' ),
			);
		}

		if ( post_type_supports( $post_type->name, 'page-attributes' ) ) {
			$properties['menu_order'] = array(
				'type'        => 'integer',
				'description' => __( 'Menu order for the post.', 'power-coworker' ),
			);
		}

		return $properties;
	}

	/**
	 * Schema for registered post meta exposed in REST.
	 *
	 * @param string $post_type Post type key.
	 * @return array|null Property schema, or null when meta is unavailable.
	 */
	private function meta_property( string $post_type ): ?array {
		if ( ! function_exists( 'get_registered_meta_keys' ) ) {
			return null;
		}

		$registered = get_registered_meta_keys( 'post', $post_type );
		if ( empty( $registered ) ) {
			return null;
		}

		$properties = array();
		foreach ( $registered as $meta_key => $args ) {
			if ( empty( $args['show_in_rest'] ) ) {
				continue;
			}

			$property                = is_array( $args['schema'] ?? null ) ? $args['schema'] : array( 'type' => 'string' );
			$property['description'] = sprintf(
				/* translators: %s: meta key name */
				__( 'Value for the "%s" meta key.', 'power-coworker' ),
				$meta_key
			);
			$properties[ $meta_key ] = $property;
		}

		if ( empty( $properties ) ) {
			return null;
		}

		return array(
			'type'        => 'object',
			'description' => __( 'Registered post meta keys exposed in the REST API.', 'power-coworker' ),
			'properties'  => $properties,
		);
	}

	/**
	 * Schema for ACF field values when ACF exposes fields on this post type via REST.
	 *
	 * @param string $post_type Post type key.
	 * @return array|null Property schema, or null when ACF is inactive or has no REST fields.
	 */
	private function acf_property( string $post_type ): ?array {
		if ( ! function_exists( 'acf_get_field_groups' ) || ! function_exists( 'acf_get_fields' ) ) {
			return null;
		}

		$field_properties = $this->acf_field_properties( $post_type );
		if ( empty( $field_properties ) ) {
			return null;
		}

		return array(
			'type'        => 'object',
			'description' => __( 'ACF custom field values for this post type (same shape as the acf object on read).', 'power-coworker' ),
			'properties'  => $field_properties,
		);
	}

	/**
	 * Collect per-field ACF REST schemas for a post type.
	 *
	 * @param string $post_type Post type key.
	 * @return array<string, array> Field name => JSON Schema fragment.
	 */
	private function acf_field_properties( string $post_type ): array {
		$properties   = array();
		$field_groups = acf_get_field_groups(
			array(
				'post_type' => $post_type,
			)
		);

		foreach ( $field_groups as $field_group ) {
			if ( empty( $field_group['show_in_rest'] ) ) {
				continue;
			}

			$properties = array_merge( $properties, $this->acf_field_group_properties( $field_group ) );
		}

		return $properties;
	}

	/**
	 * Collect REST schemas for fields in one ACF field group.
	 *
	 * @param array<string, mixed> $field_group ACF field group definition.
	 * @return array<string, array> Field name => JSON Schema fragment.
	 */
	private function acf_field_group_properties( array $field_group ): array {
		$fields = acf_get_fields( $field_group['key'] ?? '' );
		if ( ! is_array( $fields ) ) {
			return array();
		}

		$properties = array();
		foreach ( $fields as $field ) {
			$field_schema = $this->acf_single_field_schema( $field );
			if ( null === $field_schema ) {
				continue;
			}

			$properties[ $field_schema['name'] ] = $field_schema['schema'];
		}

		return $properties;
	}

	/**
	 * Build the REST schema fragment for one ACF field.
	 *
	 * @param mixed $field ACF field definition.
	 * @return array{name: string, schema: array}|null Null when the field has no name.
	 */
	private function acf_single_field_schema( $field ): ?array {
		if ( ! is_array( $field ) ) {
			return null;
		}

		$name = (string) ( $field['name'] ?? '' );
		if ( '' === $name ) {
			return null;
		}

		$field_schema = array(
			'description' => (string) ( $field['label'] ?? $name ),
		);

		if ( function_exists( 'acf_get_field_rest_schema' ) ) {
			$field_schema = array_merge( $field_schema, acf_get_field_rest_schema( $field ) );
		} else {
			$field_schema['type'] = 'string';
		}

		return array(
			'name'   => $name,
			'schema' => $field_schema,
		);
	}
}
