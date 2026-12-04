<?php
/**
 * Plugin Name: Power Coworker
 * Description: Manage AI agents and run them against your site, executing WordPress abilities client-side via the REST API.
 * Version: 0.9.0
 * Author: WP Engine
 * Author URI: https://wpengine.com
 * Plugin URI: https://wpengine.com
 * Update URI: https://wp-product-info.wpesvc.net/v1/plugins/power-coworker
 * Requires PHP: 7.4
 * Requires at least: 7.0
 * Tested up to: 7.0
 * Text Domain: power-coworker
 * License: WP Engine Terms of Service
 * License URI: https://wpengine.com/legal/terms-of-service/
 *
 * @package Power_Coworker
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'POWER_PIS_BUILD' ) ) {
	define( 'POWER_PIS_BUILD', true );
}

if ( defined( 'POWER_COWORKER_VERSION' ) ) {
	return;
}

define( 'POWER_COWORKER_VERSION', '0.9.0' );
define( 'POWER_COWORKER_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'POWER_COWORKER_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

$power_coworker_autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $power_coworker_autoload ) ) {
	require_once $power_coworker_autoload;
}
unset( $power_coworker_autoload );

add_action(
	'plugins_loaded',
	static function () {
		if ( ! Power_Base::is_power_available() ) {
			// Power (the hub) is not active: register only the gated menu so the
			// base shows the "Install Power" splash, and load no runtime.
			add_action(
				'init',
				static function () {
					Power_Base::register_gate_menu(
						array(
							'slug'       => 'coworker',
							'page_slug'  => 'power-coworker',
							'page_title' => __( 'Coworker', 'power-coworker' ),
							'menu_title' => __( 'Coworker', 'power-coworker' ),
							'priority'   => 13,
						)
					);
				}
			);
			return;
		}

		\Power_Base::ensure_ai_gateway_url();

		\WPE\AI\Coworker\Plugin::instance()->boot();
	},
	20
);

if ( ! function_exists( 'power_coworker_activate' ) ) {
	/**
	 * Runs on plugin activation.
	 *
	 * @return void
	 */
	function power_coworker_activate(): void {
		if ( function_exists( 'wpe_auth_lifecycle_enqueue_install' ) ) {
			wpe_auth_lifecycle_enqueue_install( 'power-coworker', POWER_COWORKER_VERSION );
		}
	}
}
register_activation_hook( __FILE__, 'power_coworker_activate' );
