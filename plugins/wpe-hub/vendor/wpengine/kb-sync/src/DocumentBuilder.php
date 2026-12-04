<?php
/**
 * Maps WordPress posts to Knowledge Base document payloads.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Post;

/**
 * Builds the document shape consumed by `POST /v1/kb/collections/{id}/documents`.
 *
 * @since 0.1.0
 */
class DocumentBuilder {

	/**
	 * MySQL "zero" datetime, treated as "unset".
	 *
	 * @var string
	 */
	const ZERO_DATE = '0000-00-00 00:00:00';

	/**
	 * Maximum number of outbound links captured per document (per direction).
	 *
	 * @var int
	 */
	const MAX_LINKS = 200;

	/**
	 * Memoised site language tag — request-constant, resolved once per builder.
	 *
	 * @var string|null
	 */
	private $language = null;

	/**
	 * Memoised site host, for internal-vs-external link classification.
	 *
	 * @var string|null
	 */
	private $site_host = null;

	/**
	 * Build the deterministic, slash-free document ID for a post.
	 *
	 * Stable across syncs so re-indexing upserts rather than duplicates, and
	 * recomputable at delete time from the post type and ID alone.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return string Document ID (e.g. "post_42").
	 */
	public static function document_id( WP_Post $post ): string {
		return $post->post_type . '_' . $post->ID;
	}

	/**
	 * Build the full document payload for a post.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return array<string, mixed> Document payload.
	 */
	public function build( WP_Post $post ): array {
		$document = array(
			'id'       => self::document_id( $post ),
			'title'    => (string) get_the_title( $post ),
			'content'  => $this->build_content( $post ),
			'type'     => (string) $post->post_type,
			'uri'      => (string) get_permalink( $post ),
			'language' => $this->language(),
			'metadata' => $this->build_metadata( $post ),
		);

		$created = $this->to_iso8601( (string) $post->post_date_gmt );
		if ( '' !== $created ) {
			$document['created_at'] = $created;
		}

		$modified = $this->to_iso8601( (string) $post->post_modified_gmt );
		if ( '' !== $modified ) {
			$document['modified_at'] = $modified;
		}

		/**
		 * Filters the Knowledge Base document built for a post.
		 *
		 * Lets consumers enrich or redact the payload (e.g. add custom fields)
		 * before it is sent to the gateway.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, mixed> $document The document payload.
		 * @param WP_Post              $post     The source post.
		 */
		return (array) apply_filters( 'wpe/knowledgebase/document', $document, $post );
	}

	/**
	 * Build the plain-text content body for indexing.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return string Normalised plain-text content.
	 */
	private function build_content( WP_Post $post ): string {
		// Remove HTML comments first: strip_tags() (inside wp_strip_all_tags)
		// leaves them intact, so Gutenberg block delimiters (<!-- wp:… -->) would
		// otherwise be indexed as content and pollute the search index.
		$content = (string) preg_replace( '/<!--.*?-->/s', '', (string) $post->post_content );
		$raw     = wp_strip_all_tags( strip_shortcodes( $content ) );

		$text = $this->normalise_whitespace( $raw );

		if ( '' === $text ) {
			$text = $this->normalise_whitespace( wp_strip_all_tags( (string) $post->post_excerpt ) );
		}

		if ( '' === $text ) {
			$text = (string) get_the_title( $post );
		}

		return $text;
	}

	/**
	 * Collapse runs of whitespace while preserving paragraph breaks.
	 *
	 * @param string $text The raw text.
	 *
	 * @return string Normalised text.
	 */
	private function normalise_whitespace( string $text ): string {
		$text = (string) preg_replace( '/[ \t]+/', ' ', $text );
		$text = (string) preg_replace( '/\n{3,}/', "\n\n", $text );

		return trim( $text );
	}

	/**
	 * Build the filterable metadata map.
	 *
	 * Values are scalar strings, except `internal_links` / `external_links`,
	 * which are lists of URLs (the edges of the site's knowledge graph).
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return array<string, string|string[]> Metadata key/value pairs.
	 */
	private function build_metadata( WP_Post $post ): array {
		$metadata = array();

		foreach ( $this->collect_terms( $post ) as $taxonomy => $names ) {
			$metadata[ $taxonomy ] = $names;
		}

		foreach ( $this->collect_acf( (int) $post->ID ) as $key => $value ) {
			$metadata[ $key ] = $value;
		}

		// Built-in fields are written last so a taxonomy or ACF field whose key is
		// "status", "author", or "*_links" can never shadow these.
		$metadata['status'] = (string) $post->post_status;
		$metadata['author'] = (string) get_the_author_meta( 'display_name', (int) $post->post_author );

		$links = $this->collect_links( $post );
		if ( ! empty( $links['internal'] ) ) {
			$metadata['internal_links'] = $links['internal'];
		}
		if ( ! empty( $links['external'] ) ) {
			$metadata['external_links'] = $links['external'];
		}

		return $metadata;
	}

	/**
	 * Extract unique, absolute outbound URLs from post content, split by whether
	 * they point at this site (internal) or elsewhere (external). Internal links
	 * are the edges of a site knowledge graph.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return array{internal: string[], external: string[]} Deduplicated, capped.
	 */
	private function collect_links( WP_Post $post ): array {
		$internal = array();
		$external = array();

		$content = (string) $post->post_content;
		if ( '' === $content || ! preg_match_all( '/href\s*=\s*["\']([^"\']+)["\']/i', $content, $matches ) ) {
			return array(
				'internal' => array(),
				'external' => array(),
			);
		}

		$site_host = $this->site_host();
		foreach ( $matches[1] as $href ) {
			$url = $this->to_absolute( trim( (string) html_entity_decode( $href ) ) );
			if ( '' === $url ) {
				continue;
			}

			$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
			if ( '' !== $site_host && $host === $site_host ) {
				if ( count( $internal ) < self::MAX_LINKS ) {
					$internal[ $url ] = true;
				}
			} elseif ( count( $external ) < self::MAX_LINKS ) {
				$external[ $url ] = true;
			}

			// Stop only once both directions have hit their independent caps.
			if ( count( $internal ) >= self::MAX_LINKS && count( $external ) >= self::MAX_LINKS ) {
				break;
			}
		}

		return array(
			'internal' => array_keys( $internal ),
			'external' => array_keys( $external ),
		);
	}

	/**
	 * Normalise an href to an absolute http(s) URL, or '' to drop it.
	 *
	 * Skips in-page anchors and non-navigational schemes (mailto:, tel:, etc.);
	 * resolves protocol- and root-relative URLs against the site home.
	 *
	 * @param string $href The raw href value.
	 *
	 * @return string Absolute URL, or '' when it should be ignored.
	 */
	private function to_absolute( string $href ): string {
		if ( '' === $href || 0 === strpos( $href, '#' ) ) {
			return '';
		}

		if ( preg_match( '#^https?://#i', $href ) ) {
			return esc_url_raw( $href );
		}

		if ( 0 === strpos( $href, '//' ) ) {
			return esc_url_raw( ( is_ssl() ? 'https:' : 'http:' ) . $href );
		}

		if ( 0 === strpos( $href, '/' ) ) {
			return esc_url_raw( home_url( $href ) );
		}

		return '';
	}

	/**
	 * The site's host, lowercased and memoised, for internal-link detection.
	 *
	 * @return string Host (e.g. "example.com"), or '' when unresolvable.
	 */
	private function site_host(): string {
		if ( null === $this->site_host ) {
			$this->site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		}

		return $this->site_host;
	}

	/**
	 * Collect comma-joined term names per public taxonomy for the post.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return array<string, string> Taxonomy slug => comma-joined term names.
	 */
	private function collect_terms( WP_Post $post ): array {
		$out        = array();
		$taxonomies = get_object_taxonomies( $post->post_type, 'names' );

		foreach ( $taxonomies as $taxonomy ) {
			$terms = get_the_terms( $post, $taxonomy );

			if ( ! is_array( $terms ) || empty( $terms ) ) {
				continue;
			}

			$names = array();
			foreach ( $terms as $term ) {
				$names[] = $term->name;
			}

			$out[ sanitize_key( $taxonomy ) ] = implode( ', ', $names );
		}

		return $out;
	}

	/**
	 * Collect scalar Advanced Custom Fields values, when ACF is active.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return array<string, string> Field key => scalar string value.
	 */
	private function collect_acf( int $post_id ): array {
		if ( ! function_exists( 'get_fields' ) ) {
			return array();
		}

		$fields = get_fields( $post_id );

		if ( ! is_array( $fields ) ) {
			return array();
		}

		$out = array();
		foreach ( $fields as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$out[ 'acf_' . sanitize_key( (string) $key ) ] = (string) $value;
			}
		}

		return $out;
	}

	/**
	 * Convert a GMT MySQL datetime to an RFC 3339 / ISO 8601 string.
	 *
	 * @param string $mysql_gmt MySQL datetime in GMT (Y-m-d H:i:s).
	 *
	 * @return string ISO 8601 timestamp, or empty string when unset/invalid.
	 */
	private function to_iso8601( string $mysql_gmt ): string {
		if ( '' === $mysql_gmt || self::ZERO_DATE === $mysql_gmt ) {
			return '';
		}

		$timestamp = strtotime( $mysql_gmt . ' UTC' );

		if ( false === $timestamp ) {
			return '';
		}

		return gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * Resolve the site language tag for the document.
	 *
	 * @return string Lowercased language tag (e.g. "en-us"), or empty string.
	 */
	private function language(): string {
		if ( null === $this->language ) {
			$this->language = strtolower( (string) get_bloginfo( 'language' ) );
		}

		return $this->language;
	}
}
