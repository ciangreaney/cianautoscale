<?php
/**
 * Site Health diagnostics for Power.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Class SiteHealth
 */
class SiteHealth {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_filter( 'debug_information', array( $this, 'add_debug_information' ), 20 );
	}

	/**
	 * Append the Power section to Site Health Info.
	 *
	 * @param array<string, mixed> $info Existing debug info sections.
	 * @return array<string, mixed>
	 */
	public function add_debug_information( array $info ): array {
		$fields = $this->update_source_fields();
		$fields = array_merge( $fields, $this->plugin_status_fields() );
		$fields = array_merge( $fields, $this->knowledge_base_fields() );

		$info['power'] = array(
			'label'       => __( 'Power', 'power' ),
			'description' => __( 'Power plugin update source, installed versions, and knowledge base status.', 'power' ),
			'fields'      => $fields,
		);

		return $info;
	}

	/**
	 * Update source fields.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function update_source_fields(): array {
		return array(
			'update_source' => array(
				'label' => __( 'Update source', 'power' ),
				'value' => $this->update_source_label(),
			),
		);
	}

	/**
	 * One Site Health row per Power plugin: install status/version and PIS cache.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function plugin_status_fields(): array {
		$fields = array();

		foreach ( $this->power_plugin_inventory() as $entry ) {
			$cache = null;
			if ( class_exists( 'WpePluginUpdater' ) ) {
				$cache = \WpePluginUpdater::get_cache_snapshot( $entry['slug'] );
			}

			$fields[ 'plugin_' . $entry['slug'] ] = array(
				'label' => $entry['name'],
				'value' => $this->format_plugin_status_value( $entry, $cache ),
			);
		}

		return $fields;
	}

	/**
	 * Knowledge base status fields.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function knowledge_base_fields(): array {
		$enabled = (bool) get_option( 'wpe_kb_sync_enabled', false );

		if ( ! $enabled ) {
			return array(
				'knowledge_base' => array(
					'label' => __( 'Knowledge Base', 'power' ),
					'value' => __( 'Disabled', 'power' ),
				),
			);
		}

		$fields = array(
			'knowledge_base'          => array(
				'label' => __( 'Knowledge Base', 'power' ),
				'value' => __( 'Enabled', 'power' ),
			),
			'kb_selected_post_types'  => array(
				'label' => __( 'Selected post types', 'power' ),
				'value' => $this->selected_post_types_label(),
			),
			'kb_indexable_post_types' => array(
				'label' => __( 'Indexable post types', 'power' ),
				'value' => $this->indexable_post_types_label(),
			),
		);

		$fields                        = array_merge( $fields, $this->kb_index_status_fields() );
		$fields['kb_collection_bound'] = $this->kb_collection_bound_field();

		return $fields;
	}

	/**
	 * Label for selected KB post types.
	 *
	 * @return string
	 */
	private function selected_post_types_label(): string {
		$selected = get_option( 'wpe_kb_settings_post_types', array() );
		if ( ! is_array( $selected ) || empty( $selected ) ) {
			return __( '(none)', 'power' );
		}

		return implode( ', ', array_map( 'strval', $selected ) );
	}

	/**
	 * Site Health fields derived from KB index status.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function kb_index_status_fields(): array {
		$fields = array();
		$status = apply_filters( 'wpe/knowledgebase/index_status', null );
		if ( ! is_array( $status ) ) {
			return $fields;
		}

		$fields['kb_sync_status'] = array(
			'label' => __( 'Sync status', 'power' ),
			'value' => isset( $status['status'] ) ? (string) $status['status'] : '',
		);

		if ( ! empty( $status['timestamp'] ) ) {
			$fields['kb_last_index'] = array(
				'label' => __( 'Last index activity', 'power' ),
				'value' => gmdate( 'Y-m-d H:i:s', (int) $status['timestamp'] ) . ' GMT',
			);
		}

		if ( isset( $status['total'] ) && (int) $status['total'] > 0 ) {
			$indexed               = isset( $status['items_indexed'] ) ? (int) $status['items_indexed'] : 0;
			$total                 = (int) $status['total'];
			$percent               = isset( $status['progress'] ) ? (int) $status['progress'] : 0;
			$fields['kb_progress'] = array(
				'label' => __( 'Index progress', 'power' ),
				'value' => sprintf( '%1$d / %2$d (%3$d%%)', $indexed, $total, $percent ),
			);
		}

		if ( ! empty( $status['message'] ) && isset( $status['status'] ) && 'error' === $status['status'] ) {
			$fields['kb_error'] = array(
				'label' => __( 'Index error', 'power' ),
				'value' => (string) $status['message'],
			);
		}

		return $fields;
	}

	/**
	 * Site Health field for KB collection binding.
	 *
	 * @return array<string, string>
	 */
	private function kb_collection_bound_field(): array {
		$collection = get_option( 'wpe_kb_sync_collection', array() );
		$bound      = is_array( $collection ) && ! empty( $collection['collection_id'] );

		return array(
			'label' => __( 'Collection bound', 'power' ),
			'value' => $bound ? __( 'Yes', 'power' ) : __( 'No', 'power' ),
		);
	}

	/**
	 * Human-readable update source label.
	 *
	 * @return string
	 */
	private function update_source_label(): string {
		if ( defined( 'POWER_UPDATE_SOURCE' ) && '' !== POWER_UPDATE_SOURCE ) {
			return (string) POWER_UPDATE_SOURCE;
		}

		if ( class_exists( 'WpePluginUpdater' ) ) {
			return \WpePluginUpdater::PIS_BASE_URL;
		}

		return \Power_Base_Installer::PIS_BASE_URL;
	}

	/**
	 * Inventory rows for hub and extensions.
	 *
	 * @return array<int, array<string, string>>
	 */
	private function power_plugin_inventory(): array {
		$service_names = $this->service_name_map();
		$inventory     = array();

		$inventory[] = $this->inventory_entry(
			\Power_Base::HUB_SLUG,
			__( 'Power', 'power' )
		);

		foreach ( Extensions::extension_pages() as $slug => $page_slug ) {
			unset( $page_slug );
			$name        = isset( $service_names[ $slug ] ) ? $service_names[ $slug ] : $slug;
			$inventory[] = $this->inventory_entry( $slug, $name );
		}

		return $inventory;
	}

	/**
	 * Build one inventory entry.
	 *
	 * @param string $slug Deploy slug.
	 * @param string $name Display name.
	 * @return array<string, string>
	 */
	private function inventory_entry( string $slug, string $name ): array {
		$basename = Extensions::plugin_basename( $slug );
		if ( \Power_Base::HUB_SLUG === $slug ) {
			$status = $this->hub_install_status();
		} else {
			$status = Extensions::status( $slug );
		}

		$version = $this->plugin_version( $basename );

		$update_available = '';
		if ( class_exists( 'WpePluginUpdater' ) && '' !== $version ) {
			$snapshot = \WpePluginUpdater::get_cache_snapshot( $slug );
			if ( 'hit' === $snapshot['state'] && '' !== $snapshot['pis_version'] && version_compare( $version, $snapshot['pis_version'], '<' ) ) {
				$update_available = $snapshot['pis_version'];
			}
		}

		return array(
			'slug'             => $slug,
			'name'             => $name,
			'status'           => $status,
			'version'          => $version,
			'update_available' => $update_available,
		);
	}

	/**
	 * Hub install status for Site Health inventory.
	 *
	 * @return string
	 */
	private function hub_install_status(): string {
		if ( \Power_Base::is_hub_active() ) {
			return 'active';
		}

		if ( \Power_Base::is_hub_installed() ) {
			return 'inactive';
		}

		return 'not_installed';
	}

	/**
	 * Read a plugin version from the installed-plugins list.
	 *
	 * @param string $basename Plugin basename.
	 * @return string
	 */
	private function plugin_version( string $basename ): string {
		$this->ensure_plugins_api_loaded();
		if ( ! function_exists( 'get_plugins' ) ) {
			return '';
		}

		$all = get_plugins();
		if ( ! isset( $all[ $basename ]['Version'] ) ) {
			return '';
		}

		return (string) $all[ $basename ]['Version'];
	}

	/**
	 * Load plugin.php when get_plugins() is unavailable (e.g. WP-CLI, REST).
	 *
	 * @return void
	 */
	private function ensure_plugins_api_loaded(): void {
		if ( function_exists( 'get_plugins' ) ) {
			return;
		}

		if ( ! function_exists( 'plugin_basename' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
	}

	/**
	 * Map deploy slugs to service display names.
	 *
	 * @return array<string, string>
	 */
	private function service_name_map(): array {
		$map = array();
		foreach ( ServicesGrid::get_services_catalog() as $service ) {
			if ( empty( $service['plugin_slug'] ) ) {
				continue;
			}
			$map[ (string) $service['plugin_slug'] ] = (string) $service['name'];
		}

		$map[ \Power_Base::HUB_SLUG ] = __( 'Power', 'power' );

		return $map;
	}

	/**
	 * Format install status, version, and PIS cache for one plugin row.
	 *
	 * Site Health escapes string values with esc_html(), so combine install and
	 * cache details on one line separated by semicolons.
	 *
	 * @param array<string, string>      $entry Inventory entry.
	 * @param array<string, string>|null $cache PIS cache snapshot, if available.
	 * @return string
	 */
	private function format_plugin_status_value( array $entry, ?array $cache ): string {
		$inventory = $this->format_plugin_inventory_value( $entry );

		if ( null === $cache ) {
			return $inventory;
		}

		return $inventory . '; update cache: ' . $this->format_cache_snapshot( $cache );
	}

	/**
	 * Format one plugin inventory row.
	 *
	 * @param array<string, string> $entry Inventory entry.
	 * @return string
	 */
	private function format_plugin_inventory_value( array $entry ): string {
		$parts = array(
			sprintf( 'status: %s', $entry['status'] ),
		);

		if ( '' !== $entry['version'] ) {
			$parts[] = sprintf( 'version: %s', $entry['version'] );
		} else {
			$parts[] = 'version: —';
		}

		if ( '' !== $entry['update_available'] ) {
			$parts[] = sprintf( 'update available: %s', $entry['update_available'] );
		}

		return implode( '; ', $parts );
	}

	/**
	 * Format a PIS cache snapshot for Site Health.
	 *
	 * @param array<string, string> $snapshot Cache snapshot.
	 * @return string
	 */
	private function format_cache_snapshot( array $snapshot ): string {

		$parts = array( 'state: ' . $snapshot['state'] );

		if ( 'hit' === $snapshot['state'] && '' !== $snapshot['pis_version'] ) {
			$parts[] = 'PIS version: ' . $snapshot['pis_version'];
		}

		if ( 'error' === $snapshot['state'] && '' !== $snapshot['error_code'] ) {
			$parts[] = 'error: ' . $snapshot['error_code'];
		}

		if ( '' !== $snapshot['expires_at'] ) {
			$parts[] = 'expires: ' . $snapshot['expires_at'];
		}

		return implode( '; ', $parts );
	}

	/**
	 * Label for indexable post types.
	 *
	 * @return string
	 */
	private function indexable_post_types_label(): string {
		$types = apply_filters( 'wpe/knowledgebase/indexed_post_types', array() );
		if ( is_array( $types ) && ! empty( $types ) ) {
			return implode( ', ', array_map( 'strval', $types ) );
		}

		return __( 'Unavailable (Power Chatbot must be active for live indexable types)', 'power' );
	}
}
