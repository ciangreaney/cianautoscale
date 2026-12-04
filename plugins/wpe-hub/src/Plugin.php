<?php
/**
 * Main plugin class for Power.
 *
 * @package WPE\AI\Power
 */

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Class Plugin
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Admin settings page controller.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Ability audit log page controller.
	 *
	 * @var AbilityAuditLog
	 */
	private $ability_audit_log;

	/**
	 * Site Health diagnostics controller.
	 *
	 * @var SiteHealth
	 */
	private $site_health;

	/**
	 * Power Abilities API registrations.
	 *
	 * @var Abilities
	 */
	private $abilities;

	/**
	 * Returns the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$core = \WPE\AI\Auth\Core::instance();

		$this->settings          = new Settings( $core->register(), $core->client(), $core->token() );
		$this->ability_audit_log = new AbilityAuditLog( $core->audit_log() );
		$this->site_health       = new SiteHealth();
		$this->abilities         = new Abilities();

		// Register the Overview menu on init — translating menu titles earlier
		// (this runs at plugins_loaded) triggers WP 6.7's "textdomain loaded too
		// early" notice.
		add_action( 'init', array( $this, 'register_menu' ) );

		$this->init_hooks();
	}

	/**
	 * Register the Overview page with the shared Power menu. Hooked to `init` so
	 * translation of the menu titles happens after textdomains are ready.
	 *
	 * @return void
	 */
	public function register_menu(): void {
		\Power_Base::boot(
			array(
				'slug'       => \Power_Base::HUB_SLUG,
				'page_slug'  => \Power_Base::MENU_SLUG,
				'page_title' => __( 'Overview', 'power' ),
				'menu_title' => __( 'Overview', 'power' ),
				'callback'   => array( $this->settings, 'render_settings' ),
				'priority'   => 1,
			)
		);
	}

	/**
	 * Register plugin hooks.
	 *
	 * @return void
	 */
	private function init_hooks(): void {
		$this->settings->init_hooks();
		$this->ability_audit_log->init_hooks();
		$this->site_health->init_hooks();
		$this->abilities->init_hooks();
		add_action( 'rest_api_init', array( Rest\Routes::class, 'register' ) );
	}

	/**
	 * Activation routine.
	 *
	 * @return void
	 */
	public static function activate(): void {
		if ( ! extension_loaded( 'openssl' ) ) {
			deactivate_plugins( plugin_basename( POWER_HUB_PLUGIN_DIR . 'wpe-hub.php' ) );
			wp_die(
				esc_html__( 'Power requires the OpenSSL PHP extension. Please enable it and try again.', 'power' ),
				esc_html__( 'Plugin Activation Error', 'power' ),
				array( 'back_link' => true )
			);
		}

		if ( ! class_exists( '\WPE\AI\Auth\Core' ) && function_exists( 'wpe_auth_core_load_highest' ) ) {
			wpe_auth_core_load_highest();
		}

		\WPE\AI\Auth\Core::activate();

		if ( function_exists( 'wpe_auth_lifecycle_enqueue_install' ) ) {
			wpe_auth_lifecycle_enqueue_install( 'power', POWER_HUB_VERSION );
		}

		self::signal_plugin_status( 'active' );
		self::mark_abilities_dirty();
	}

	/**
	 * Signal deactivation without deleting shared credentials or connections.
	 *
	 * @since 0.16.2
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		if ( ! class_exists( '\WPE\AI\Auth\Core' ) && function_exists( 'wpe_auth_core_load_highest' ) ) {
			wpe_auth_core_load_highest();
		}

		self::signal_plugin_status( 'inactive' );
		self::mark_abilities_dirty();
	}

	/**
	 * Send a signed plugin lifecycle heartbeat when the site is connected.
	 *
	 * @param string $status Plugin status.
	 * @return void
	 */
	private static function signal_plugin_status( string $status ): void {
		$is_connected = function_exists( 'wpe_auth_is_connected' )
			? wpe_auth_is_connected()
			: (bool) get_option( 'wpe_auth_registered', false )
				&& '' !== (string) get_option( 'wpe_auth_client_id', '' );
		if ( ! $is_connected ) {
			return;
		}

		if ( function_exists( 'wpe_auth_send_heartbeat' ) ) {
			$result = wpe_auth_send_heartbeat( array( 'plugin_status' => $status ) );
		} else {
			$core   = \WPE\AI\Auth\Core::instance();
			$result = $core->heartbeat()->send( array( 'plugin_status' => $status ) );
		}

		if ( is_wp_error( $result ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Best-effort lifecycle signal diagnostic.
			error_log( 'Power lifecycle heartbeat failed: ' . $result->get_error_code() );
		}
	}

	/**
	 * Mark the ability catalog dirty, including during early activation timing.
	 *
	 * @return void
	 */
	private static function mark_abilities_dirty(): void {
		if ( function_exists( 'wpe_auth_mark_abilities_dirty' ) ) {
			wpe_auth_mark_abilities_dirty();
			return;
		}

		$core = \WPE\AI\Auth\Core::instance();
		$core->heartbeat()->mark_abilities_dirty();
	}

	/**
	 * Returns the Settings sub-component.
	 *
	 * @return Settings
	 */
	public function settings() {
		return $this->settings;
	}
}
