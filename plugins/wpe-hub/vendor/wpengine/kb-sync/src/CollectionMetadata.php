<?php
/**
 * Builds the structured collection metadata pushed to the gateway alongside
 * the human-readable description.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Assembles the JSONB `metadata` payload the gateway persists on a
 * collection. The gateway's KB search tool composer reads these keys to
 * render human labels ("Posts", "Pages") in tool descriptions, to surface
 * site identity (title/URL) in the tool opener, and to fold the tagline
 * into the tool description's `About:` clause.
 *
 * @since 0.2.0
 */
class CollectionMetadata {

	/**
	 * Build the metadata payload for the given indexed post types.
	 *
	 * @param string[] $post_types Indexed post-type slugs (from the sync target filter).
	 *
	 * @return array<string, mixed> Metadata object; keys are omitted when their source is empty.
	 */
	public function build( array $post_types ): array {
		$metadata = array();

		$site = $this->site_metadata();
		if ( array() !== $site ) {
			$metadata['site'] = $site;
		}

		$types = $this->post_type_metadata( $post_types );
		if ( array() !== $types ) {
			$metadata['post_types'] = $types;
		}

		return $metadata;
	}

	/**
	 * Collect the site fields (url, title, tagline). Keys are omitted when
	 * empty so the gateway sees only populated values.
	 *
	 * @return array<string, string>
	 */
	private function site_metadata(): array {
		$site = array();

		$url = trim( (string) home_url() );
		if ( '' !== $url ) {
			// home_url()'s scheme follows is_ssl(), so it differs between an
			// admin request (create/refresh) and a WP-Cron reconcile loopback,
			// which would churn the stored value. Pin it to the site's
			// configured scheme so every context produces an identical URL.
			$scheme      = ( 0 === strpos( (string) get_option( 'home' ), 'https://' ) ) ? 'https' : 'http';
			$site['url'] = set_url_scheme( $url, $scheme );
		}

		$title = trim( (string) get_bloginfo( 'name' ) );
		if ( '' !== $title ) {
			$site['title'] = $title;
		}

		$tagline = trim( (string) get_bloginfo( 'description' ) );
		if ( '' !== $tagline ) {
			$site['tagline'] = $tagline;
		}

		return $site;
	}

	/**
	 * For each indexed post-type slug, capture its display label (and
	 * description when set) so the gateway can pair the machine slug with
	 * the human word in tool descriptions.
	 *
	 * @param string[] $post_types Indexed slugs.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function post_type_metadata( array $post_types ): array {
		$out = array();

		foreach ( $post_types as $slug ) {
			$slug = (string) $slug;
			if ( '' === $slug ) {
				continue;
			}

			$entry = $this->post_type_entry( $slug );
			if ( array() !== $entry ) {
				$out[ $slug ] = $entry;
			}
		}

		return $out;
	}

	/**
	 * Extract the label / description entry for one post-type slug, or an
	 * empty array when the post type is unknown or has nothing to record.
	 *
	 * @param string $slug Post-type slug.
	 *
	 * @return array<string, string> Entry keyed by 'label' and/or 'description'.
	 */
	private function post_type_entry( string $slug ): array {
		$object = get_post_type_object( $slug );
		if ( null === $object ) {
			return array();
		}

		$entry = array();

		if ( isset( $object->labels->name ) ) {
			$label = trim( (string) $object->labels->name );
			if ( '' !== $label ) {
				$entry['label'] = $label;
			}
		}

		$description = trim( (string) $object->description );
		if ( '' !== $description ) {
			$entry['description'] = $description;
		}

		return $entry;
	}
}
