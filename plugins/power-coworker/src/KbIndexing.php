<?php
/**
 * Coworker knowledge-base indexing: post-type filter and enable flag.
 *
 * When Coworker KB grounding is enabled, indexes all public post types and
 * registers a filter at priority 30 (after the chatbot plugin at 20) so the
 * broader Coworker scope wins when both plugins are active.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Coworker\Rest\Catalog;

/**
 * Applies Coworker KB grounding to the kb-sync indexed-post-types contract.
 *
 * @since 0.5.0
 */
class KbIndexing {

	/**
	 * Non-autoloaded flag: Coworker KB grounding is enabled on this site.
	 *
	 * @var string
	 */
	const OPTION_GROUNDING_ENABLED = 'wpe_coworker_kb_grounding_enabled';

	/**
	 * Filter priority — runs after the chatbot plugin (20).
	 *
	 * @var int
	 */
	const FILTER_PRIORITY = 30;

	/**
	 * Metadata key holding the JSON-encoded grounding map on agents.
	 *
	 * @var string
	 */
	const GROUNDING_KBS_META_KEY = 'grounding_kbs';

	/**
	 * Built-in post types excluded from the public indexing set (kb-sync parity).
	 *
	 * @var string[]
	 */
	const INTERNAL_POST_TYPES = array(
		'attachment',
		'revision',
		'nav_menu_item',
		'custom_css',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_block',
		'wp_template',
		'wp_template_part',
		'wp_global_styles',
		'wp_navigation',
		'wp_font_family',
		'wp_font_face',
	);

	/**
	 * Singleton instance.
	 *
	 * @var KbIndexing|null
	 */
	private static $instance = null;

	/**
	 * Returns the singleton instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter(
			'wpe/knowledgebase/indexed_post_types',
			array( $this, 'filter_indexed_post_types' ),
			self::FILTER_PRIORITY
		);
	}

	/**
	 * Whether Coworker KB grounding is enabled on this site.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return (bool) get_option( self::OPTION_GROUNDING_ENABLED, false );
	}

	/**
	 * Persist the Coworker KB grounding enable flag.
	 *
	 * @param bool $enabled Whether Coworker KB grounding is on.
	 *
	 * @return void
	 */
	public function set_enabled( bool $enabled ): void {
		update_option( self::OPTION_GROUNDING_ENABLED, $enabled, false );
	}

	/**
	 * Filter callback: return all public post types when Coworker grounding is on.
	 *
	 * @param string[] $post_types Incoming slugs from earlier filter callbacks.
	 *
	 * @return string[] Post-type slugs to index.
	 */
	public function filter_indexed_post_types( array $post_types ): array {
		if ( ! $this->is_enabled() ) {
			return $post_types;
		}

		unset( $post_types );

		return self::public_post_type_slugs();
	}

	/**
	 * Sync the enable flag from an agent create/update payload.
	 *
	 * @param array<string, mixed> $fields Agent fields (tools + metadata).
	 *
	 * @return void
	 */
	public function sync_from_agent_fields( array $fields ): void {
		$this->set_enabled( $this->fields_have_site_kb_grounding( $fields ) );
	}

	/**
	 * Whether agent fields ground on this site's knowledge-base collection.
	 *
	 * @param array<string, mixed> $fields Agent fields.
	 *
	 * @return bool
	 */
	public function fields_have_site_kb_grounding( array $fields ): bool {
		$site_kb_id = self::site_kb_collection_id();
		if ( '' === $site_kb_id ) {
			return false;
		}

		// tools[] is authoritative when present (including an empty list after a
		// partial PATCH). metadata.grounding_kbs is only consulted when tools were
		// omitted so stale metadata cannot keep grounding enabled after removal.
		if ( array_key_exists( 'tools', $fields ) && is_array( $fields['tools'] ) ) {
			return $this->tools_ground_site_kb( $fields, $site_kb_id );
		}

		return $this->metadata_grounds_site_kb( $fields, $site_kb_id );
	}

	/**
	 * All public, offerable post-type slugs (kb-sync default selection).
	 *
	 * @return string[]
	 */
	public static function public_post_type_slugs(): array {
		if ( class_exists( '\WPE\AI\KnowledgeBase\Sync\Plugin' ) ) {
			$settings = \WPE\AI\KnowledgeBase\Sync\Plugin::instance()->settings();

			return $settings->default_slugs();
		}

		return self::fallback_public_slugs();
	}

	/**
	 * Resolve the site KB collection id from the kb-sync binding option.
	 *
	 * @return string Collection id, or empty when unbound.
	 */
	public static function site_kb_collection_id(): string {
		$binding = get_option( Catalog::KB_BINDING_OPTION, array() );
		if ( is_array( $binding ) && isset( $binding['collection_id'] ) ) {
			return (string) $binding['collection_id'];
		}

		return '';
	}

	/**
	 * Public post-type slugs without the kb-sync package loaded.
	 *
	 * @return string[]
	 */
	private static function fallback_public_slugs(): array {
		$objects = get_post_types( array(), 'objects' );
		if ( array() === $objects ) {
			$names = get_post_types( array( 'public' => true ), 'names' );

			return array_values( array_map( 'strval', $names ) );
		}

		$out = array();

		foreach ( $objects as $object ) {
			if ( in_array( (string) $object->name, self::INTERNAL_POST_TYPES, true ) ) {
				continue;
			}

			if ( ! (bool) $object->public && ! (bool) $object->show_ui ) {
				continue;
			}

			if ( (bool) $object->public ) {
				$out[] = (string) $object->name;
			}
		}

		return $out;
	}

	/**
	 * Whether tools[] includes a knowledge_base entry for the site collection.
	 *
	 * @param array<string, mixed> $fields     Agent fields.
	 * @param string               $site_kb_id Site KB collection id.
	 *
	 * @return bool
	 */
	private function tools_ground_site_kb( array $fields, string $site_kb_id ): bool {
		$tools = isset( $fields['tools'] ) && is_array( $fields['tools'] ) ? $fields['tools'] : array();

		foreach ( $tools as $tool ) {
			if ( ! is_array( $tool ) ) {
				continue;
			}

			if ( 'knowledge_base' !== ( $tool['type'] ?? null ) ) {
				continue;
			}

			if ( (string) ( $tool['collection_id'] ?? '' ) === $site_kb_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether grounding_kbs metadata includes the site KB collection.
	 *
	 * @param array<string, mixed> $fields     Agent fields.
	 * @param string               $site_kb_id Site KB collection id.
	 *
	 * @return bool
	 */
	private function metadata_grounds_site_kb( array $fields, string $site_kb_id ): bool {
		$metadata = isset( $fields['metadata'] ) && is_array( $fields['metadata'] )
			? $fields['metadata']
			: array();
		$raw      = $metadata[ self::GROUNDING_KBS_META_KEY ] ?? '';

		if ( ! is_string( $raw ) || '' === $raw ) {
			return false;
		}

		$map = json_decode( $raw, true );
		if ( ! is_array( $map ) ) {
			return false;
		}

		return array_key_exists( $site_kb_id, $map );
	}
}
