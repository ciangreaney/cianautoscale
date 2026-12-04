<?php
/**
 * Power Base — shared sidebar, hub gate, and installer library.
 *
 * @package PowerBase
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'POWER_BASE_VERSION' ) ) {
	define( 'POWER_BASE_VERSION', trim( (string) file_get_contents( __DIR__ . '/VERSION' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local VERSION file.
	define( 'POWER_BASE_DIR', plugin_dir_path( __FILE__ ) );
	define( 'POWER_BASE_URL', plugin_dir_url( __FILE__ ) );
}

if ( ! class_exists( 'Power_Base' ) ) {

	require_once __DIR__ . '/includes/class-power-base-menu.php';
	require_once __DIR__ . '/includes/class-power-base-installer.php';
	require_once __DIR__ . '/includes/class-power-base-migrator.php';
	require_once __DIR__ . '/includes/class-power-base-gate.php';
	require_once __DIR__ . '/includes/class-power-base.php';

	add_action( 'plugins_loaded', array( 'Power_Base', 'init' ), -998 );
}
