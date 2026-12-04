<?php
/**
 * Uninstall handler for Power.
 *
 * @package Power_Hub
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/vendor/wpengine/auth/auth.php';

$power_hub_client_id = (string) get_option( 'wpe_auth_client_id', '' );
// Best-effort: uninstall removes the plugin either way, so a failed
// deregistration is not allowed to block cleanup. Unlike the Settings
// disconnect there is nothing left to retry from.
\WPE\AI\Auth\Core::deregister_catalog( $power_hub_client_id );
\WPE\AI\Auth\Core::clear_all();
unset( $power_hub_client_id );

if ( ! class_exists( 'WpePluginUpdater' ) ) {
	require_once __DIR__ . '/vendor/wpengine/updater/includes/class-wpe-plugin-updater.php';
}
WpePluginUpdater::clear( 'wpe-hub' );

delete_transient( 'wpe_hub_plugin_manifest' );
// Literal copy of \WPE\AI\Power\FirstRun::OPTION — uninstall.php runs without
// the plugin's autoloader, so the class constant is not reachable here.
delete_option( 'power_first_run_completed' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk-delete of per-user admin notice transients during uninstall; no WP API equivalent for wildcard transient deletion.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_wpe_hub_admin_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_wpe_hub_admin_' ) . '%'
	)
);
