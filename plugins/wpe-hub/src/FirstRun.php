<?php
/**
 * First-run onboarding completion state for the Power Overview.
 *
 * @package WPE\AI\Power
 */

declare( strict_types=1 );

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Tracks whether the site has completed the post-connect first-run flow.
 */
class FirstRun {

	/**
	 * Site option key — set when an admin completes or skips first-run.
	 *
	 * @var string
	 */
	public const OPTION = 'power_first_run_completed';

	/**
	 * Whether first-run has been completed for this site.
	 *
	 * @return bool
	 */
	public static function is_completed(): bool {
		return (bool) get_option( self::OPTION, false );
	}

	/**
	 * Whether first-run is done, completing it when it has nothing left to do.
	 *
	 * A site can arrive with every tool the flow offers already installed and
	 * active — an upgrade from an earlier release, a restored backup, a cloned
	 * staging copy. The screen would then walk the admin through activating
	 * plugins they already activated, so it is recorded as completed the same
	 * way the Continue button records it and the visitor lands on the Overview.
	 * Resolving it here, before the bootstrap payload is built, means the app is
	 * never handed the first-run state and cannot flash it.
	 *
	 * An empty tool list never auto-completes: nothing has been verified, so
	 * the flow is left to run.
	 *
	 * @since 0.15.0
	 *
	 * @return bool
	 */
	public static function resolve_completed(): bool {
		if ( self::is_completed() ) {
			return true;
		}

		if ( ! self::all_tools_active( ServicesGrid::first_run_plugin_slugs() ) ) {
			return false;
		}

		self::mark_completed();

		// Read the option back rather than assuming the write landed. Reporting
		// completed on a failed write would send the payload `overview` while
		// is_completed() — and so Coworker's popout gate — still says otherwise,
		// and onboarding would reappear on the next load anyway.
		return self::is_completed();
	}

	/**
	 * Whether every plugin the first-run flow lists is installed and active.
	 *
	 * @since 0.15.0
	 *
	 * @param array<int, string> $slugs Extension directory slugs the flow lists.
	 * @return bool False when the flow lists no plugins.
	 */
	private static function all_tools_active( array $slugs ): bool {
		if ( array() === $slugs ) {
			return false;
		}

		foreach ( $slugs as $slug ) {
			// Both checks: is_active() only reads the active_plugins option, and
			// completing the flow is a one-way, persisted decision. Core prunes
			// stale entries (wp-admin/admin.php runs validate_active_plugins()
			// before admin_enqueue_scripts, where this resolves), so a plugin
			// listed as active with no files on disk should be unreachable — but
			// one stat is cheaper than wrongly skipping onboarding forever.
			// has_plugin_file() rather than is_installed(), which would answer
			// from the same option and make this check a no-op.
			if ( ! Extensions::has_plugin_file( $slug ) || ! Extensions::is_active( $slug ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Mark first-run as completed.
	 *
	 * @return void
	 */
	public static function mark_completed(): void {
		update_option( self::OPTION, true, false );
	}

	/**
	 * Clear first-run state (e.g. on disconnect).
	 *
	 * @return void
	 */
	public static function reset(): void {
		delete_option( self::OPTION );
	}
}
