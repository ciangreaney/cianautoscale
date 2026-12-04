<?php
/**
 * Ability Audit Log admin page for the Power hub.
 *
 * Registers the debug-gated submenu, enqueues the hub admin app, and
 * localizes audit log entries from the shared auth library.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Ability Audit Log page controller.
 */
class AbilityAuditLog {

	/**
	 * Menu slug for the audit log page.
	 *
	 * @var string
	 */
	public const MENU_SLUG = 'power-ability-audit';

	/**
	 * Capability required to view the page.
	 *
	 * @var string
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Number of most-recent entries to display.
	 *
	 * @var int
	 */
	private const DISPLAY_LIMIT = 200;

	/**
	 * Resolved admin-page hook suffix.
	 *
	 * @var string
	 */
	private $hook_suffix = '';

	/**
	 * Audit log reader from the auth library.
	 *
	 * @var \WPE\AI\Auth\AuditLog
	 */
	private $audit_log;

	/**
	 * Constructor.
	 *
	 * @param \WPE\AI\Auth\AuditLog $audit_log Audit log reader.
	 */
	public function __construct( \WPE\AI\Auth\AuditLog $audit_log ) {
		$this->audit_log = $audit_log;
	}

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 91 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register the debug-gated submenu under Overview.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		if ( ! self::is_debug_enabled() ) {
			return;
		}

		$title  = __( 'Ability audit log', 'power' );
		$parent = apply_filters( 'wpe_auth_core_connect_page', \WPE\AI\Auth\Connect::DEFAULT_PAGE_SLUG );
		$hook   = add_submenu_page(
			$parent,
			$title,
			$title,
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render' )
		);

		$this->hook_suffix = (string) $hook;
	}

	/**
	 * Render the React mount point.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'power' ) );
		}

		echo '<div id="power-hub-root"></div>';
	}

	/**
	 * Enqueue the hub admin app on this page only.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 *
	 * @return void
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}

		$asset_file = POWER_HUB_PLUGIN_DIR . 'admin/build/admin.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file; // NOSONAR -- wp-scripts manifest.
		if ( ! is_array( $asset ) ) {
			return;
		}

		$dependencies = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : array();
		$version      = isset( $asset['version'] ) ? (string) $asset['version'] : POWER_HUB_VERSION;

		if ( file_exists( POWER_HUB_PLUGIN_DIR . 'admin/build/admin.css' ) ) {
			wp_enqueue_style(
				Settings::HANDLE,
				POWER_HUB_PLUGIN_URL . 'admin/build/admin.css',
				array(),
				$version
			);
		}

		wp_enqueue_script(
			Settings::HANDLE,
			POWER_HUB_PLUGIN_URL . 'admin/build/admin.js',
			$dependencies,
			$version,
			true
		);

		wp_localize_script(
			Settings::HANDLE,
			'powerHub',
			$this->bootstrap_data()
		);
	}

	/**
	 * Build the PHP → JS bootstrap payload for the audit log view.
	 *
	 * @return array<string, mixed>
	 */
	private function bootstrap_data(): array {
		$connected = function_exists( 'wpe_auth_is_connected' ) && (bool) wpe_auth_is_connected();

		return array(
			'view'       => 'auditLog',
			'entries'    => $this->entries(),
			'debugOnly'  => true,
			'nav'        => array(
				'items'     => \Power_Base_Menu::nav_items( self::MENU_SLUG ),
				'connected' => $connected,
			),
			'connection' => array(
				'connected'   => $connected,
				'projectName' => (string) get_option( 'wpe_auth_project_name', '' ),
				'hasError'    => (bool) get_option( 'wpe_auth_registration_error', false ),
			),
			'consoleUrl' => $connected ? esc_url_raw( \WPE\AI\Auth\Core::console_url() ) : '',
		);
	}

	/**
	 * Fetch and shape recent audit log entries for the React app.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function entries(): array {
		$rows = $this->audit_log->recent_entries( self::DISPLAY_LIMIT );

		$user_ids = array();
		foreach ( $rows as $row ) {
			$id = isset( $row['wp_user_id'] ) ? (int) $row['wp_user_id'] : 0;
			if ( $id > 0 ) {
				$user_ids[] = $id;
			}
		}

		if ( ! empty( $user_ids ) ) {
			cache_users( array_unique( $user_ids ) );
		}

		return array_map( array( $this, 'shape_entry' ), $rows );
	}

	/**
	 * Shape one raw audit log row for the JS app.
	 *
	 * @param array<string, mixed> $row Raw DB row.
	 *
	 * @return array<string, mixed>
	 */
	private function shape_entry( array $row ): array {
		$wp_user_id = isset( $row['wp_user_id'] ) ? (int) $row['wp_user_id'] : 0;
		$user       = $wp_user_id > 0 ? get_userdata( $wp_user_id ) : false;

		return array(
			'id'             => isset( $row['id'] ) ? (int) $row['id'] : 0,
			'eventType'      => (string) ( $row['event_type'] ?? '' ),
			'success'        => ! empty( $row['success'] ),
			'wpUserId'       => $wp_user_id > 0 ? $wp_user_id : null,
			'wpUserLogin'    => false !== $user ? $user->user_login : null,
			'routeType'      => (string) ( $row['route_type'] ?? '' ),
			'abilityName'    => (string) ( $row['ability_name'] ?? '' ),
			'wpeUserSubject' => (string) ( $row['wpe_user_subject'] ?? '' ),
			'reason'         => (string) ( $row['reason'] ?? '' ),
			'createdAt'      => (string) ( $row['created_at'] ?? '' ),
		);
	}

	/**
	 * Whether the audit log is exposed only when WPE_HUB_DEBUG is on.
	 *
	 * @return bool
	 */
	private static function is_debug_enabled(): bool {
		return defined( 'WPE_HUB_DEBUG' ) && WPE_HUB_DEBUG;
	}
}
