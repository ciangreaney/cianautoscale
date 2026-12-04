<?php
/**
 * Builds the plugin inventory the read-only list ability returns.
 *
 * Split out of {@see Plugins} because reporting what is installed is a separate
 * job from registering the abilities or changing anything: this class only
 * reads, and reads update state from the same `update_plugins` site transient
 * the Plugins screen in wp-admin renders, so the two never disagree.
 *
 * The caller ({@see Plugins::list_plugins()}) owns the capability check.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class PluginInventory
 *
 * Describes every installed plugin and its update status.
 */
class PluginInventory {

	/**
	 * Read access to the installed plugin set.
	 *
	 * @var InstalledPlugins
	 */
	private InstalledPlugins $installed;

	/**
	 * Constructor.
	 *
	 * @since 0.6.0
	 */
	public function __construct() {
		$this->installed = new InstalledPlugins();
	}

	/**
	 * Build the complete plugin inventory.
	 *
	 * Deliberately unpaginated and unfiltered: callers are told the counts are
	 * exact, which is only true if every installed plugin is included.
	 *
	 * @since 0.6.0
	 *
	 * @return array<string, mixed> Inventory payload.
	 */
	public function payload(): array {
		$updates = $this->update_data();
		$rows    = array();

		foreach ( $this->installed->all() as $file => $data ) {
			$rows[] = $this->plugin_row( (string) $file, (array) $data, $updates );
		}

		$available = $this->count_status( $rows, 'update-available' );
		$unknown   = $this->count_status( $rows, 'unknown' );
		$active    = count( array_filter( wp_list_pluck( $rows, 'active' ) ) );

		return array(
			'total_count'                 => count( $rows ),
			'active_count'                => $active,
			'inactive_count'              => count( $rows ) - $active,
			'updates_available_count'     => $available,
			'unknown_update_status_count' => $unknown,
			'updates_allowed'             => $this->installed->updates_allowed(),
			'update_check'                => array(
				'checked'          => ! empty( $updates['checked'] ),
				'last_checked_gmt' => $updates['last_checked_gmt'],
			),
			'plugins'                     => $rows,
			'message'                     => $this->inventory_message( $available, $unknown, count( $rows ) ),
		);
	}

	/**
	 * One inventory row for an installed plugin.
	 *
	 * @param string               $file    Plugin file, e.g. `akismet/akismet.php`.
	 * @param array<string, mixed> $data    Plugin headers from get_plugins().
	 * @param array<string, mixed> $updates Normalised update data.
	 * @return array<string, mixed> Inventory row.
	 */
	private function plugin_row( string $file, array $data, array $updates ): array {
		$new_version = $this->available_version( $file, $updates );

		if ( '' !== $new_version ) {
			$status = 'update-available';
		} elseif ( isset( $updates['checked'][ $file ] ) ) {
			$status = 'up-to-date';
		} else {
			$status = 'unknown';
		}

		return array(
			'plugin_file'    => $file,
			'name'           => isset( $data['Name'] ) ? (string) $data['Name'] : $file,
			'version'        => isset( $data['Version'] ) ? (string) $data['Version'] : '',
			'slug'           => $this->installed->slug( $file ),
			'active'         => \is_plugin_active( $file ),
			'network_active' => \is_plugin_active_for_network( $file ),
			'update_status'  => $status,
			'new_version'    => '' !== $new_version ? $new_version : null,
		);
	}

	/**
	 * Model-facing inventory summary. Mentions unchecked plugins so "0 updates
	 * available" is not read as "everything is current" when WordPress has not
	 * run an update check yet.
	 *
	 * @param int $available Plugins with an update available.
	 * @param int $unknown   Plugins WordPress has not checked.
	 * @param int $total     Installed plugins.
	 * @return string
	 */
	private function inventory_message( int $available, int $unknown, int $total ): string {
		if ( $unknown > 0 ) {
			return sprintf(
				/* translators: 1: plugins with an update available, 2: total installed plugins, 3: plugins not yet checked for updates */
				__( '%1$d of %2$d installed plugins have an update available. WordPress has not yet checked %3$d of them for updates.', 'power-coworker' ),
				$available,
				$total,
				$unknown
			);
		}

		return sprintf(
			/* translators: 1: number of plugins with an update available, 2: total number of installed plugins */
			__( '%1$d of %2$d installed plugins have an update available.', 'power-coworker' ),
			$available,
			$total
		);
	}

	/**
	 * Count inventory rows carrying a given update status.
	 *
	 * @param array<int, array<string, mixed>> $rows   Inventory rows.
	 * @param string                           $status Status to count.
	 * @return int
	 */
	private function count_status( array $rows, string $status ): int {
		$statuses = wp_list_pluck( $rows, 'update_status' );

		return count( array_keys( $statuses, $status, true ) );
	}

	/**
	 * Normalise WordPress's cached plugin update data.
	 *
	 * Read from the `update_plugins` site transient — the same source the
	 * Plugins screen renders, so the two never disagree. When the transient is
	 * absent no update check has run yet, and every plugin's status is reported
	 * as unknown rather than silently as up to date.
	 *
	 * @return array<string, mixed> Keys: `response`, `checked`, `last_checked_gmt`.
	 */
	private function update_data(): array {
		$transient = get_site_transient( 'update_plugins' );
		// The transient is a stdClass in core, but read through get_object_vars()
		// so an unexpected shape (or a false cache miss) degrades to empty data
		// instead of reading properties off whatever was stored.
		$stored = is_object( $transient ) ? get_object_vars( $transient ) : array();

		$response     = isset( $stored['response'] ) && is_array( $stored['response'] ) ? $stored['response'] : array();
		$checked      = isset( $stored['checked'] ) && is_array( $stored['checked'] ) ? $stored['checked'] : array();
		$last_checked = isset( $stored['last_checked'] ) ? (int) $stored['last_checked'] : 0;

		return array(
			'response'         => $response,
			'checked'          => $checked,
			'last_checked_gmt' => $last_checked > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $last_checked ) : null,
		);
	}

	/**
	 * The version an update offers for a plugin, or '' when none is offered.
	 *
	 * Update entries are stdClass objects in core but are tolerated as arrays
	 * too: the transient is third-party writable through the
	 * `pre_set_site_transient_update_plugins` filter.
	 *
	 * @param string               $file    Plugin file.
	 * @param array<string, mixed> $updates Normalised update data.
	 * @return string New version, or '' when up to date or unknown.
	 */
	private function available_version( string $file, array $updates ): string {
		$entry = $updates['response'][ $file ] ?? null;
		$entry = is_object( $entry ) ? get_object_vars( $entry ) : $entry;

		if ( ! is_array( $entry ) || ! isset( $entry['new_version'] ) || ! is_scalar( $entry['new_version'] ) ) {
			return '';
		}

		return (string) $entry['new_version'];
	}
}
