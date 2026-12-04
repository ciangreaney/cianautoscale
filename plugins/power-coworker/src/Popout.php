<?php
/**
 * Always-on admin popout launcher.
 *
 * Enqueues a small launcher on every wp-admin page so the agent can be opened
 * anywhere; the heavier chat bundle is code-split and loaded on first open. A
 * local `navigate` tool plus a localStorage-persisted session id let the agent
 * follow the user across page loads.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the admin-wide popout mount point and assets.
 *
 * @since 0.1.0
 */
class Popout {

	/**
	 * Script/style handle for the popout.
	 *
	 * @var string
	 */
	const HANDLE = 'power-coworker-popout';

	/**
	 * Capability required to see the popout.
	 *
	 * @var string
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Register the admin-wide hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_footer', array( $this, 'render_root' ) );
	}

	/**
	 * Enqueue the popout launcher on every admin page (for permitted users).
	 *
	 * @return void
	 */
	public function enqueue(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// Avoid double-mounting on the full app page, which already renders chat.
		if ( $this->is_app_page() || ! PopoutAvailability::is_enabled() ) {
			return;
		}

		if ( Assets::enqueue_app( self::HANDLE, 'popout' ) ) {
			Assets::enqueue_abilities_bridge( self::HANDLE . '-abilities' );
			wp_localize_script( self::HANDLE, 'powerCoworker', AdminPage::bootstrap_data() );
		}
	}

	/**
	 * Render the popout mount point in the admin footer.
	 *
	 * @return void
	 */
	public function render_root(): void {
		if (
			! current_user_can( self::CAPABILITY )
			|| $this->is_app_page()
			|| ! PopoutAvailability::is_enabled()
		) {
			return;
		}

		echo '<div id="power-coworker-popout-root"></div>';
	}

	/**
	 * Whether the current request is a page that should not show the popout.
	 *
	 * Suppresses the popout on the agents app page (which already renders the
	 * full chat UI) and on any page registered via the
	 * `power_coworker_popout_excluded_pages` filter.
	 *
	 * @return bool
	 */
	private function is_app_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only page check; no state change.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		$excluded = apply_filters(
			'power_coworker_popout_excluded_pages',
			(array) apply_filters( 'wpe_wp_agent_popout_excluded_pages', array( AdminPage::MENU_SLUG ) )
		);

		return in_array( $page, (array) $excluded, true );
	}
}
