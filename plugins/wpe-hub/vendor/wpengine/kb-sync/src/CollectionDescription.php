<?php
/**
 * Builds the human-readable collection description used for LLM grounding.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Generates the collection `description` that tells the grounding LLM what the
 * collection holds. Retained alongside structured metadata during migration.
 *
 * @since 0.1.0
 */
class CollectionDescription {

	/**
	 * Build the description for the given indexed post types.
	 *
	 * @param string[] $post_types Indexed post-type slugs.
	 *
	 * @return string Description sentence.
	 */
	public function build( array $post_types ): string {
		$sentence = sprintf(
			'This collection contains posts and post_meta content for the site URL %s',
			home_url()
		);

		$title = trim( (string) get_bloginfo( 'name' ) );
		if ( '' !== $title ) {
			$sentence .= sprintf( ', with site title "%s"', $title );
		}

		$tagline = trim( (string) get_bloginfo( 'description' ) );
		if ( '' !== $tagline ) {
			$sentence .= sprintf( ', with site tagline "%s"', $tagline );
		}

		if ( ! empty( $post_types ) ) {
			$sentence .= sprintf(
				', for each of the following post types: %s. Use the slug in brackets when filtering by type',
				implode( ', ', $this->type_tokens( $post_types ) )
			);
		}

		return $sentence . '.';
	}

	/**
	 * Render each post type as `name (slug)`.
	 *
	 * @param string[] $post_types Post-type slugs.
	 *
	 * @return string[] Rendered tokens.
	 */
	private function type_tokens( array $post_types ): array {
		$tokens = array();

		foreach ( $post_types as $slug ) {
			$object = get_post_type_object( $slug );
			$name   = ( null !== $object && isset( $object->labels->name ) && '' !== (string) $object->labels->name )
				? (string) $object->labels->name
				: $slug;

			$tokens[] = sprintf( '%s (%s)', $name, $slug );
		}

		return $tokens;
	}
}
