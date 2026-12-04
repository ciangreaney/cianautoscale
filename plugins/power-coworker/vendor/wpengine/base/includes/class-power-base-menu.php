<?php
/**
 * Power sidebar registration and parent menu shell.
 *
 * @package PowerBase
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

/**
 * Class Power_Base_Menu
 */
class Power_Base_Menu {

	/**
	 * Menu icon asset, relative to the library root.
	 *
	 * A menu-optimised derivative of the official WP Engine logomark: the brand
	 * file is a 336x336 canvas whose artwork only spans 64..272, so a third of it
	 * is transparent padding and the mark renders at roughly 12px in the 20px slot
	 * WordPress gives menu icons. This copy crops the viewBox to the artwork and
	 * carries core's own menu-icon tone so it sits at dashicon weight.
	 *
	 * @var string
	 */
	private const MENU_ICON_PATH = 'assets/images/power-logomark-white.svg';

	/**
	 * Registered extension pages keyed by slug.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private static $extensions = array();

	/**
	 * Whether the parent menu has been registered this request.
	 *
	 * @var bool
	 */
	private static $parent_registered = false;

	/**
	 * Store an extension registration for admin_menu.
	 *
	 * @param array<string, mixed> $args Extension registration args.
	 * @return void
	 */
	public static function register( array $args ): void {
		$slug = isset( $args['slug'] ) ? sanitize_key( (string) $args['slug'] ) : '';
		if ( '' === $slug ) {
			return;
		}

		self::$extensions[ $slug ] = $args;
	}

	/**
	 * Register the top-level Power menu and all extension submenus.
	 *
	 * @return void
	 */
	public static function register_menus(): void {
		if ( ! self::user_can_access_any_extension() ) {
			return;
		}

		self::register_parent_menu();
		self::register_extension_submenus();
	}

	/**
	 * Reset registry state for PHPUnit isolation.
	 *
	 * @internal Test helper only.
	 *
	 * @return void
	 */
	public static function reset_registry_for_tests(): void {
		self::$extensions        = array();
		self::$parent_registered = false;
	}

	/**
	 * Whether the top-level Power menu was registered on this request.
	 *
	 * @return bool
	 */
	public static function is_parent_registered(): bool {
		return self::$parent_registered;
	}

	/**
	 * Return registered extensions sorted by priority.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function get_extensions(): array {
		$extensions = self::$extensions;

		uasort(
			$extensions,
			static function ( array $a, array $b ): int {
				$a_priority = isset( $a['priority'] ) ? (int) $a['priority'] : 10;
				$b_priority = isset( $b['priority'] ) ? (int) $b['priority'] : 10;

				if ( $a_priority === $b_priority ) {
					return strcmp( (string) ( $a['menu_title'] ?? '' ), (string) ( $b['menu_title'] ?? '' ) );
				}

				return $a_priority <=> $b_priority;
			}
		);

		return $extensions;
	}

	/**
	 * Whether the current user can access at least one registered extension page.
	 *
	 * @return bool
	 */
	private static function user_can_access_any_extension(): bool {
		return ! empty( self::accessible_extensions() );
	}

	/**
	 * Capability for the parent menu: first extension the current user can access.
	 *
	 * WordPress hides the parent menu when the user lacks this capability, so it
	 * must match a submenu the user can reach (not always manage_options).
	 *
	 * @return string
	 */
	private static function parent_menu_capability(): string {
		$first = self::first_accessible_extension();

		return null !== $first
			? self::extension_capability( $first )
			: Power_Base::REQUIRED_CAPABILITY;
	}

	/**
	 * Register the parent Power menu once.
	 *
	 * @return void
	 */
	private static function register_parent_menu(): void {
		if ( self::$parent_registered ) {
			return;
		}

		$first = self::first_accessible_extension();
		if ( null === $first ) {
			return;
		}

		add_menu_page(
			Power_Base::brand_name(),
			Power_Base::brand_name(),
			self::parent_menu_capability(),
			Power_Base::MENU_SLUG,
			$first['callback'],
			self::menu_icon_data_uri(),
			Power_Base::MENU_POSITION
		);

		self::$parent_registered = true;
	}

	/**
	 * Register each extension as a submenu under Power.
	 *
	 * The parent page slug is created by add_menu_page(); skip re-adding it here
	 * so WordPress does not show a duplicate first submenu entry.
	 *
	 * @return void
	 */
	private static function register_extension_submenus(): void {
		$overview_title = null;

		foreach ( self::accessible_extensions() as $extension ) {
			$page_slug = isset( $extension['page_slug'] ) ? (string) $extension['page_slug'] : Power_Base::MENU_SLUG;

			// The hub registers its Overview page under the parent slug itself.
			// Don't add it as a separate submenu; instead relabel the parent's
			// auto-created first submenu to the hub's title (below).
			if ( Power_Base::MENU_SLUG === $page_slug ) {
				$overview_title = (string) ( $extension['menu_title'] ?? '' );
				continue;
			}

			add_submenu_page(
				Power_Base::MENU_SLUG,
				(string) ( $extension['page_title'] ?? '' ),
				(string) ( $extension['menu_title'] ?? '' ),
				self::extension_capability( $extension ),
				$page_slug,
				$extension['callback']
			);
		}

		self::adjust_parent_submenu( $overview_title );
	}

	/**
	 * Fix up the parent submenu item WordPress auto-creates as a duplicate of the
	 * top-level "Power" entry (added on the first add_submenu_page call).
	 *
	 * When the hub is active it owns the parent page, so relabel that item to the
	 * hub's Overview title. When only extensions are present there is no Overview
	 * page, so remove the stray duplicate entirely — leaving just the extensions.
	 *
	 * @param string|null $overview_title Hub Overview label, or null when the hub is absent.
	 * @return void
	 */
	private static function adjust_parent_submenu( ?string $overview_title ): void {
		global $submenu;

		if ( empty( $submenu[ Power_Base::MENU_SLUG ] ) ) {
			return;
		}

		foreach ( $submenu[ Power_Base::MENU_SLUG ] as $index => $item ) {
			if ( ! isset( $item[2] ) || Power_Base::MENU_SLUG !== $item[2] ) {
				continue;
			}

			if ( null !== $overview_title ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Relabelling the auto-added parent submenu is a standard WP admin-menu technique.
				$submenu[ Power_Base::MENU_SLUG ][ $index ][0] = $overview_title;
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Removing the auto-added parent-duplicate submenu is a standard WP admin-menu technique.
				unset( $submenu[ Power_Base::MENU_SLUG ][ $index ] );
			}

			break;
		}
	}

	/**
	 * Return extensions the current user can access.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function accessible_extensions(): array {
		$accessible = array();

		foreach ( self::get_extensions() as $slug => $extension ) {
			if ( current_user_can( self::extension_capability( $extension ) ) ) {
				$accessible[ $slug ] = $extension;
			}
		}

		return $accessible;
	}

	/**
	 * Resolve the capability required for an extension admin page.
	 *
	 * @param array<string, mixed> $extension Extension registration args.
	 * @return string
	 */
	private static function extension_capability( array $extension ): string {
		$capability = (string) ( $extension['capability'] ?? Power_Base::REQUIRED_CAPABILITY );

		return '' !== $capability ? $capability : Power_Base::REQUIRED_CAPABILITY;
	}

	/**
	 * Return the lowest-priority accessible extension used as the parent page callback.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function first_accessible_extension(): ?array {
		$extensions = self::accessible_extensions();
		if ( empty( $extensions ) ) {
			return null;
		}

		$first = reset( $extensions );
		return ( false !== $first ) ? $first : null;
	}

	/**
	 * Build the header navigation items from the Power submenu, mirroring the
	 * WordPress sidebar (Overview first, extensions next), filtered to pages the
	 * current user can access. Empty when Power is not active.
	 *
	 * Shared helper so every Power surface (Overview, Connector, …) renders the
	 * same top-bar links from a single source of truth.
	 *
	 * @param string                $active_slug Slug of the current page; marks the matching item active.
	 * @param array<string, string> $icons       Optional slug → PDS icon-name map for item icons.
	 * @return array<int, array{label: string, url: string, slug: string, icon: string|null, active: bool}>
	 */
	public static function nav_items( string $active_slug = '', array $icons = array() ): array {
		if ( ! Power_Base::is_hub_active() ) {
			return array();
		}

		$menus = $GLOBALS['submenu'] ?? array();
		if ( ! is_array( $menus ) || ! isset( $menus[ Power_Base::MENU_SLUG ] ) || ! is_array( $menus[ Power_Base::MENU_SLUG ] ) ) {
			return array();
		}

		$items = array();
		foreach ( $menus[ Power_Base::MENU_SLUG ] as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry[0], $entry[1], $entry[2] ) ) {
				continue;
			}
			if ( ! current_user_can( (string) $entry[1] ) ) {
				continue;
			}
			$slug    = (string) $entry[2];
			$items[] = array(
				'label'  => self::clean_menu_title( (string) $entry[0] ),
				'url'    => (string) menu_page_url( $slug, false ),
				'slug'   => $slug,
				'icon'   => $icons[ $slug ] ?? null,
				'active' => $active_slug === $slug,
			);
		}

		return $items;
	}

	/**
	 * Reduce a WordPress menu title to clean display text, dropping any
	 * update/count bubble span before stripping remaining markup.
	 *
	 * @param string $title Raw menu title.
	 * @return string Clean label.
	 */
	private static function clean_menu_title( string $title ): string {
		$title = (string) preg_replace( '/<span[^>]*>.*?<\/span>/', '', $title );

		return wp_strip_all_tags( $title );
	}

	/**
	 * Build the base64 SVG data URI for the top-level menu icon.
	 *
	 * A `data:image/svg+xml;base64,` icon is the only custom icon WordPress
	 * treats as a first-class SVG: wp-admin/menu-header.php then paints it as a
	 * background on `div.wp-menu-image.svg`, which core already sizes and centres
	 * (`background-size: 20px auto; background-position: center`) in the standard,
	 * folded, and responsive menu slots alike. Passing any other URL makes core
	 * emit a bare `<img>` that has to be sized and positioned by hand, and that
	 * only renders at all if the library's asset URL resolves — which it does not
	 * when a plugin directory is symlinked for local development.
	 *
	 * @return string Data URI, or a dashicon slug when the asset is unreadable.
	 */
	private static function menu_icon_data_uri(): string {
		$icon_path = POWER_BASE_DIR . self::MENU_ICON_PATH;

		$icon_svg = is_readable( $icon_path )
			? file_get_contents( $icon_path ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a local SVG shipped with the library.
			: false;

		if ( false === $icon_svg || '' === $icon_svg ) {
			return 'dashicons-admin-plugins';
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required encoding for WordPress custom SVG menu icons.
		return 'data:image/svg+xml;base64,' . base64_encode( $icon_svg );
	}
}
