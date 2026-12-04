<?php
/**
 * WPE Plugin Updater — shared self-update library.
 *
 * Lets WP Engine plugins check the Product Info Service (PIS) for newer
 * releases and surface them through the native WordPress update UI. Multiple
 * plugins can bundle a copy; the version-gated loader ensures only the highest
 * version initialises at runtime. A plugin opts in purely by declaring an
 * `Update URI` header pointing at its PIS endpoint — WordPress then dispatches
 * the `update_plugins_<host>` filter to this library for it.
 *
 * @package WpePluginUpdater
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WPE_PLUGIN_UPDATER_VERSION' ) ) {
	define( 'WPE_PLUGIN_UPDATER_VERSION', trim( (string) file_get_contents( __DIR__ . '/VERSION' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local VERSION file.
}

/*
 * Include the class inside a class_exists guard so that if the loader somehow
 * runs twice we do not redefine the class, then boot the single instance.
 */
if ( ! class_exists( 'WpePluginUpdater' ) ) {

	require_once __DIR__ . '/includes/class-wpe-plugin-updater-remote.php';
	require_once __DIR__ . '/includes/class-wpe-plugin-updater.php';

	WpePluginUpdater::boot();
}
