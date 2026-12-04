<?php
/**
 * Plugin Name: Power
 * Description: Connects your WordPress site to WP Engine platform services.
 * Version: 0.16.3
 * Author: WP Engine
 * Author URI: https://wpengine.com
 * Plugin URI: https://wpengine.com
 * Update URI: https://wp-product-info.wpesvc.net/v1/plugins/wpe-hub
 * Requires PHP: 7.4
 * Requires at least: 7.0
 * Tested up to: 7.0
 * Text Domain: power
 * License: WP Engine Terms of Service
 * License URI: https://wpengine.com/legal/terms-of-service/
 *
 * @package Power_Hub
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'POWER_PIS_BUILD' ) ) {
	define( 'POWER_PIS_BUILD', true );
}

if ( defined( 'POWER_HUB_VERSION' ) ) {
	return;
}

define( 'POWER_HUB_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'POWER_HUB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

$power_hub_file_data = get_file_data(
	__FILE__,
	array(
		'Version' => 'Version',
	)
);
define(
	'POWER_HUB_VERSION',
	'' !== ( $power_hub_file_data['Version'] ?? '' )
		? (string) $power_hub_file_data['Version']
		: '0.0.0'
);

$power_hub_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $power_hub_autoload ) ) {
	require_once $power_hub_autoload;
}
unset( $power_hub_autoload );

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( 'Power_Base' ) ) {
			Power_Base::ensure_ai_gateway_url();
		}
	},
	19
);

add_action(
	'plugins_loaded',
	static function () {
		\WPE\AI\Power\Plugin::instance();
	},
	20
);

add_action(
	'plugins_loaded',
	static function () {
		\WPE\AI\Power\AcfAi::register();
	},
	21
);

register_activation_hook( __FILE__, array( \WPE\AI\Power\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \WPE\AI\Power\Plugin::class, 'deactivate' ) );

/**
 * Adds a Settings link to the plugin row on the Plugins page.
 *
 * @param array<string> $links Existing action links.
 * @return array<string>
 */
function power_hub_plugin_action_links( array $links ): array {
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'admin.php?page=' . Power_Base::MENU_SLUG ) ),
		esc_html__( 'Overview', 'power' )
	);

	array_unshift( $links, $settings_link );

	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'power_hub_plugin_action_links' );
