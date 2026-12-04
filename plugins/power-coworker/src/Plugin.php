<?php
/**
 * WPE WP Agent orchestrator.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

use WPE\AI\Coworker\Rest\Agents;
use WPE\AI\Coworker\Rest\Catalog;
use WPE\AI\Coworker\Rest\Sessions;

/**
 * Singleton that wires the plugin's components and registers their hooks once:
 * the REST controllers, the admin page, and the always-on admin popout.
 *
 * @since 0.1.0
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether hooks have been registered.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Admin page component (admin requests only).
	 *
	 * @var AdminPage|null
	 */
	private ?AdminPage $admin_page = null;

	/**
	 * Constructor — private to enforce the singleton.
	 */
	private function __construct() {}

	/**
	 * Returns the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register hooks once.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		KbIndexing::instance()->register();

		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Server-side abilities (discovered client-side via core-abilities).
		( new ServerAbilities() )->register();

		// Built-in default ability groups (post CRUD + Openverse image search).
		add_action( 'wp_abilities_api_categories_init', array( 'WPE\\AI\\Coworker\\DefaultAbilities', 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( 'WPE\\AI\\Coworker\\DefaultAbilities', 'register' ) );

		if ( is_admin() ) {
			$this->admin_page = new AdminPage();

			// Register the menu on init — translating titles at plugins_loaded
			// triggers WP 6.7's "textdomain loaded too early" notice.
			add_action( 'init', array( $this, 'register_menu' ) );

			$this->admin_page->register();
			( new Popout() )->register();
		}
	}

	/**
	 * Register the Coworker page with the shared Power menu (hooked to init).
	 *
	 * @return void
	 */
	public function register_menu(): void {
		if ( null === $this->admin_page ) {
			return;
		}

		\Power_Base::boot(
			array(
				'slug'       => 'coworker',
				'page_slug'  => AdminPage::MENU_SLUG,
				'page_title' => __( 'Coworker', 'power-coworker' ),
				'menu_title' => __( 'Coworker', 'power-coworker' ),
				'callback'   => array( $this->admin_page, 'render' ),
				'priority'   => 13,
			)
		);
	}

	/**
	 * Register every REST controller's routes. Hooked to `rest_api_init` (a named
	 * method rather than a closure so it can be unhooked by tests or other code).
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		( new Agents() )->register();
		( new Sessions() )->register();
		( new Catalog() )->register();
		( new Rest\KbGrounding() )->register();
	}
}
