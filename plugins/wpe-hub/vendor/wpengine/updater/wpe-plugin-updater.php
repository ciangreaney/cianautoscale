<?php
/**
 * WPE Plugin Updater — backwards-compatibility shim for pre-rename loaders.
 *
 * Plugins that bundled this library before it became the `wpengine/updater`
 * Composer package ship a loader hardcoded to
 * `require_once $winner['path'] . '/wpe-plugin-updater.php'`. Both loader
 * generations share one registry and one set of function names, so on a site
 * running both, the copy that loads first owns the `plugins_loaded` callback
 * while the highest-versioned copy wins the sort — a legacy loader can
 * therefore ask this (newer) directory for the old entry filename.
 *
 * That require lands here. `updater.php` is guarded on `WpePluginUpdater`, the
 * same class name the legacy copy defines, so either entry point boots exactly
 * one instance.
 *
 * Never remove this file. The loaders that need it are in released ZIPs on
 * live sites and cannot be updated.
 *
 * @package WpePluginUpdater
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

/*
 * Guarded, because the caller is a loader we do not control and cannot be
 * asked to check first. If a half-finished deployment leaves this shim without
 * its target, the library must degrade to "not loaded" rather than white-screen
 * every request — the same rule the loaders follow.
 */
if ( is_readable( __DIR__ . '/updater.php' ) ) {
	require_once __DIR__ . '/updater.php';
}
