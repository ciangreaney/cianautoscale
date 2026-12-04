<?php
/**
 * Server-side abilities registered by this plugin via the WordPress Abilities
 * API. They are discovered client-side automatically by @wordpress/core-abilities
 * (fetched over REST) and become tools like any other ability.
 *
 * Two read-only context abilities live here: `power-coworker/get-site-info`
 * (WordPress/PHP versions, active theme + plugins, published content counts),
 * which helps agents such as the Site Health Advisor reason about the site,
 * and `power-coworker/get-current-user`, which grounds "who am I acting as, and
 * what am I allowed to do?" in the acting WordPress user rather than a guess.
 *
 * `get-current-user` registers only below WordPress 7.1-beta1: from 7.1 core
 * ships `core/get-user-info`, which covers the same ground.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Registers this plugin's server-side abilities and their category.
 *
 * @since 0.1.0
 */
class ServerAbilities {

	/**
	 * Ability category slug (distinct from the client-side `power-coworker`
	 * category the JS bridge registers, to avoid a duplicate registration when
	 * core-abilities mirrors server categories into the client store).
	 */
	const CATEGORY = 'power-coworker-server';

	/**
	 * Maximum number of granted capabilities reported by get-current-user.
	 *
	 * A plugin-heavy site can grant an administrator several hundred
	 * capabilities, and every one of them costs the model context it could spend
	 * on the task. The list is therefore bounded and flags its own truncation;
	 * the capabilities that gate this plugin's own abilities are reported
	 * separately and in full, so an agent can still reason about what it may do.
	 */
	const MAX_CAPABILITIES = 50;

	/**
	 * The capabilities that gate the abilities this plugin ships.
	 *
	 * Curated so an agent can decide whether an action is permitted without
	 * reading the whole capability list: `read` gates the list/get abilities,
	 * the post and page write capabilities gate create/update/delete (the REST
	 * controllers behind them additionally enforce `publish_*` for a published
	 * status and `edit_others_posts` for another author's content),
	 * `manage_options` gates get-site-info, and `view_site_health_checks` gates
	 * get-site-health.
	 *
	 * A custom post type registered with its own capability set is not
	 * enumerated here — the bounded `capabilities` list covers those.
	 *
	 * @var string[]
	 */
	const GATING_CAPABILITIES = array(
		'read',
		'edit_posts',
		'publish_posts',
		'delete_posts',
		'edit_others_posts',
		'edit_pages',
		'publish_pages',
		'delete_pages',
		'moderate_comments',
		'manage_options',
		'view_site_health_checks',
	);

	/**
	 * Hook registration onto the Abilities API init actions.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_categories' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the ability category.
	 *
	 * @return void
	 */
	public function register_categories(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		// Register defensively: the Abilities API (WP 6.9+) warns on a duplicate
		// slug, so skip if something already registered this category. Use the
		// pure existence check wp_has_ability_category() — wp_get_ability_category()
		// itself warns when the slug is absent.
		if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Power Coworker', 'power-coworker' ),
				'description' => __( 'Server-side context and actions provided by the Power Coworker plugin.', 'power-coworker' ),
			)
		);
	}

	/**
	 * Register the server-side abilities.
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		$this->register_site_info_ability();

		/**
		 * Filter: power_coworker_abilities_current_user_enabled
		 *
		 * Controls whether `power-coworker/get-current-user` is registered.
		 * Defaults to true only on WordPress versions that ship no native
		 * equivalent (< 7.1-beta1); from 7.1 core registers
		 * `core/get-user-info`, and two overlapping identity tools cost the
		 * model context and invite it to pick the wrong one. Override to force
		 * on/off regardless of the WordPress version.
		 *
		 * Gated from the first beta rather than from 7.1 final, matching the
		 * post-CRUD gate in DefaultAbilities: a beta that already carries the
		 * core ability would otherwise register both.
		 *
		 * @since 0.6.1
		 *
		 * @param bool $enabled Whether the get-current-user ability should register.
		 */
		$current_user_enabled = (bool) apply_filters(
			'power_coworker_abilities_current_user_enabled',
			version_compare( get_bloginfo( 'version' ), '7.1-beta1', '<' )
		);
		if ( $current_user_enabled ) {
			$this->register_current_user_ability();
		}
	}

	/**
	 * Register the get-site-info ability.
	 *
	 * @return void
	 */
	private function register_site_info_ability(): void {
		wp_register_ability(
			'power-coworker/get-site-info',
			array(
				'label'               => __( 'Get site info', 'power-coworker' ),
				'description'         => __( 'Return read-only information about this WordPress site: WordPress and PHP versions, whether it is multisite, the active theme, the active plugins, and published item counts per public post type. Use it to understand the environment before making recommendations.', 'power-coworker' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					// Cast to object so it serialises as `{}` — an empty PHP array
					// becomes JSON `[]`, which providers reject for `properties`.
					'properties' => (object) array(),
					// No-argument ability: it is readonly/idempotent, so the
					// Abilities API runs it over GET with no `input` query param,
					// which arrives as null. Without a default, core validates null
					// against `type: object` and fails ("input is not of type
					// object"). This default makes normalize_input() coerce a
					// null/absent input to an empty object before validation.
					'default'    => (object) array(),
				),
				'output_schema'       => array( 'type' => 'object' ),
				// Registered directly rather than through AbstractAbilityGroup,
				// so the guard is applied explicitly here.
				'execute_callback'    => AbilityErrorGuard::wrap(
					'power-coworker/get-site-info',
					array( $this, 'get_site_info' )
				),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the get-current-user ability.
	 *
	 * @return void
	 */
	private function register_current_user_ability(): void {
		wp_register_ability(
			'power-coworker/get-current-user',
			array(
				'label'               => __( 'Get current user', 'power-coworker' ),
				'description'         => sprintf(
					/* translators: %d: maximum number of capabilities the response lists */
					__( 'Return the identity of the WordPress user this request is acting as: user ID, display name, role slugs, and the capabilities granted to them. Use it to answer "who am I?" or "what am I allowed to do here?", and to check permission before attempting an action, instead of assuming. It never returns an email address or any other personal detail. The granted capability list is sorted and capped at %d entries: capabilities_total is the real number and capabilities_truncated is true when entries were dropped. ability_capabilities always reports, in full, every capability that gates this plugin\'s own abilities, each mapped to true or false for this user — read that first.', 'power-coworker' ),
					self::MAX_CAPABILITIES
				),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					// Cast to object and default to an empty object for the same
					// reason as get-site-info above: a no-argument, readonly ability
					// is run over GET with no `input` param, which arrives as null.
					'properties' => (object) array(),
					'default'    => (object) array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'user_id'                => array( 'type' => 'integer' ),
						'display_name'           => array( 'type' => 'string' ),
						'roles'                  => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'capabilities'           => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'capabilities_total'     => array( 'type' => 'integer' ),
						'capabilities_truncated' => array( 'type' => 'boolean' ),
						'ability_capabilities'   => array( 'type' => 'object' ),
					),
				),
				// Registered directly rather than through AbstractAbilityGroup,
				// so the guard is applied explicitly here (as for get-site-info).
				'execute_callback'    => AbilityErrorGuard::wrap(
					'power-coworker/get-current-user',
					array( $this, 'get_current_user' )
				),
				// Any logged-in user may ask who they are. Gating this behind
				// manage_options would deny it to exactly the delegated client or
				// junior editor whose permissions an agent most needs to establish,
				// which is the point of the ability. It discloses nothing about
				// anyone else — only the caller's own identity — and no PII.
				'permission_callback' => 'is_user_logged_in',
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Build the current-user identity payload.
	 *
	 * Deliberately omits the user's email address, login and any other personal
	 * detail (PHP-30): an agent needs the acting user's permissions, not their
	 * contact details, and this payload travels to a model provider.
	 *
	 * @return array<string, mixed>|\WP_Error Identity payload, or WP_Error when no user is resolved.
	 */
	public function get_current_user() {
		$user = wp_get_current_user();

		// wp_get_current_user() always returns a WP_User; an unauthenticated
		// request gets one with ID 0. The permission callback should have stopped
		// that already, so this is belt and braces rather than the normal path.
		if ( 0 === (int) $user->ID ) {
			return new \WP_Error(
				'no_current_user',
				__( 'This request is not acting as a logged-in WordPress user.', 'power-coworker' )
			);
		}

		$roles   = array_values( array_map( 'strval', $user->roles ) );
		$granted = $this->granted_capabilities( $user, $roles );
		$total   = count( $granted );

		return array(
			'user_id'                => (int) $user->ID,
			'display_name'           => (string) $user->display_name,
			'roles'                  => $roles,
			'capabilities'           => array_slice( $granted, 0, self::MAX_CAPABILITIES ),
			'capabilities_total'     => $total,
			'capabilities_truncated' => $total > self::MAX_CAPABILITIES,
			'ability_capabilities'   => $this->ability_capabilities(),
		);
	}

	/**
	 * The capabilities granted to a user, sorted and with role names removed.
	 *
	 * WP_User::$allcaps carries the user's role names alongside their real
	 * capabilities; they are already reported in `roles`, so they are dropped
	 * here rather than read as capabilities. Sorting keeps the response — and so
	 * which entries a truncated list drops — stable between calls.
	 *
	 * @param \WP_User $user  The user to read.
	 * @param string[] $roles The user's role slugs.
	 * @return string[] Granted capability names.
	 */
	private function granted_capabilities( \WP_User $user, array $roles ): array {
		$granted = array();
		foreach ( $user->allcaps as $capability => $has ) {
			if ( $has && ! in_array( (string) $capability, $roles, true ) ) {
				$granted[] = (string) $capability;
			}
		}

		sort( $granted, SORT_STRING );

		return $granted;
	}

	/**
	 * Whether the current user holds each of the capabilities that gate this
	 * plugin's abilities.
	 *
	 * Resolved with current_user_can() rather than read from allcaps so that a
	 * site filtering capabilities dynamically (via `user_has_cap`, or a role
	 * plugin) is reported accurately.
	 *
	 * @return array<string, bool> Capability name => whether it is granted.
	 */
	private function ability_capabilities(): array {
		$capabilities = array();
		foreach ( self::GATING_CAPABILITIES as $capability ) {
			$capabilities[ $capability ] = current_user_can( $capability );
		}

		return $capabilities;
	}

	/**
	 * Build the site-info payload.
	 *
	 * @return array<string, mixed>
	 */
	public function get_site_info(): array {
		$theme = wp_get_theme();

		return array(
			'wordpress_version'        => get_bloginfo( 'version' ),
			'php_version'              => PHP_VERSION,
			'is_multisite'             => is_multisite(),
			'home_url'                 => home_url(),
			'language'                 => get_bloginfo( 'language' ),
			'active_theme'             => array(
				'name'    => $theme->get( 'Name' ),
				'version' => $theme->get( 'Version' ),
			),
			'active_plugins'           => $this->active_plugin_names(),
			// Named for what it holds: publish-only totals. The old
			// `content_counts` key read as a per-post-type total, which invited
			// models to answer "how many posts?" with a number that silently
			// excluded every draft. Exact and status-filtered counts belong to
			// power-coworker/get-at-a-glance and list-<type>.
			'published_content_counts' => $this->published_content_counts(),
		);
	}

	/**
	 * Names of the currently active plugins.
	 *
	 * @return string[]
	 */
	private function active_plugin_names(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		$names  = array();
		foreach ( $active as $file ) {
			$names[] = isset( $all[ $file ]['Name'] ) ? (string) $all[ $file ]['Name'] : (string) $file;
		}

		return $names;
	}

	/**
	 * Number of PUBLISHED items of each public post type.
	 *
	 * Deliberately publish-only: this is environment context, not an answer to a
	 * count question. Nothing here reports drafts, pending, private or trashed
	 * items — `power-coworker/get-at-a-glance` snapshots those, and list-<type>
	 * returns the exact total for a filtered query.
	 *
	 * @return array<string, int>
	 */
	private function published_content_counts(): array {
		$counts = array();
		foreach ( get_post_types( array( 'public' => true ), 'names' ) as $type ) {
			$totals          = wp_count_posts( $type );
			$counts[ $type ] = isset( $totals->publish ) ? (int) $totals->publish : 0;
		}

		return $counts;
	}
}
