<?php
/**
 * Orchestrator for built-in WP Agent ability groups.
 *
 * Registers groups on the wp_abilities_api_init and
 * wp_abilities_api_categories_init hooks (wired in Plugin::boot()),
 * making WP Agent abilities globally available to any consumer of the
 * WordPress Abilities API (MCP, REST, agents). The static guard
 * prevents double-registration if the hook fires more than once per request.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Class DefaultAbilities
 *
 * Registers the built-in WP Agent ability groups on demand.
 */
class DefaultAbilities {

	/**
	 * Whether register() has already run this request.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Whether register_categories() has already run this request.
	 *
	 * @var bool
	 */
	private static bool $categories_registered = false;

	/**
	 * Reset the registration guards.
	 *
	 * Intended for PHPUnit tearDown only — allows multiple test methods to
	 * exercise register()/register_categories() independently without cross-test
	 * state leakage.
	 *
	 * @internal
	 * @return void
	 */
	public static function reset(): void {
		self::$registered            = false;
		self::$categories_registered = false;
	}

	/**
	 * Register WP Agent ability categories.
	 *
	 * Must be called on the wp_abilities_api_categories_init action.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public static function register_categories(): void {
		if ( self::$categories_registered || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		self::$categories_registered = true;

		self::register_category_once(
			'wordpress-content',
			array(
				'label'       => __( 'WordPress Content', 'power-coworker' ),
				'description' => __( 'Abilities for reading and managing WordPress content.', 'power-coworker' ),
			)
		);

		self::register_category_once(
			'external-apis',
			array(
				'label'       => __( 'External APIs', 'power-coworker' ),
				'description' => __( 'Abilities that call third-party services.', 'power-coworker' ),
			)
		);

		self::register_category_once(
			Abilities\Plugins::CATEGORY,
			array(
				'label'       => __( 'Site Administration', 'power-coworker' ),
				'description' => __( 'Abilities for inspecting and changing how this WordPress site is configured.', 'power-coworker' ),
			)
		);
	}

	/**
	 * Register an ability category unless the slug is already registered.
	 *
	 * Category slugs like "external-apis" are intentionally generic and may be
	 * shared across WP Engine plugins active on the same site. The Abilities API
	 * emits a `_doing_it_wrong` notice (WP 6.9+) when a slug is registered twice,
	 * so we register defensively — the first plugin to run wins, and the shared
	 * definitions are equivalent.
	 *
	 * @param string               $slug Category slug.
	 * @param array<string, mixed> $args Category args (label, description).
	 *
	 * @return void
	 */
	private static function register_category_once( string $slug, array $args ): void {
		// Use wp_has_ability_category() (a pure existence check) rather than
		// wp_get_ability_category(), which routes through get_registered() and
		// emits a _doing_it_wrong notice when the slug is absent.
		if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( $slug ) ) {
			return;
		}

		wp_register_ability_category( $slug, $args );
	}

	/**
	 * Register all enabled WP Agent ability groups.
	 *
	 * Idempotent: subsequent calls within the same request are no-ops.
	 * Ability availability is controlled by filters so site operators can
	 * disable or re-enable individual groups without code changes.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( self::$registered || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		self::$registered = true;

		$groups = array();

		/**
		 * Filter: power_coworker_abilities_posts_enabled
		 *
		 * Controls whether CRUD abilities for REST-enabled post types are
		 * registered. Defaults to true only on WordPress versions that do not
		 * ship these abilities natively (< 7.2-beta1). Override to force on/off
		 * regardless of the WordPress version.
		 *
		 * Replaces `wpe_wp_agent_abilities_posts_enabled`, which is still applied
		 * first so existing integrations keep working.
		 *
		 * @since 0.5.0 Renamed from `wpe_wp_agent_abilities_posts_enabled`.
		 *
		 * @param bool $enabled Whether post CRUD abilities should register.
		 */
		$posts_enabled = (bool) apply_filters(
			'power_coworker_abilities_posts_enabled',
			(bool) apply_filters(
				'wpe_wp_agent_abilities_posts_enabled',
				version_compare( get_bloginfo( 'version' ), '7.2-beta1', '<' )
			)
		);
		if ( $posts_enabled ) {
			$groups[] = new Abilities\Posts();
		}

		/**
		 * Filter: power_coworker_abilities_counts_enabled
		 *
		 * Controls whether the At a Glance snapshot ability is registered.
		 * Defaults to true on all WordPress versions: core ships no equivalent.
		 *
		 * @since 0.6.0
		 *
		 * @param bool $enabled Whether the At a Glance ability should register.
		 */
		$counts_enabled = (bool) apply_filters( 'power_coworker_abilities_counts_enabled', true );
		if ( $counts_enabled ) {
			$groups[] = new Abilities\Counts();
		}

		/**
		 * Filter: power_coworker_abilities_comments_enabled
		 *
		 * Controls whether the comment listing and moderation abilities are
		 * registered. Defaults to true on all WordPress versions: core ships no
		 * equivalent abilities. Set to false to keep agents out of comment
		 * moderation entirely, regardless of what the signed-in user's
		 * capabilities would otherwise allow.
		 *
		 * @since 0.9.0
		 *
		 * @param bool $enabled Whether the comment abilities should register.
		 */
		$comments_enabled = (bool) apply_filters( 'power_coworker_abilities_comments_enabled', true );
		if ( $comments_enabled ) {
			$groups[] = new Abilities\Comments();
		}

		/**
		 * Filter: power_coworker_abilities_openverse_enabled
		 *
		 * Controls whether the Openverse image search ability is registered.
		 * Defaults to true on all WordPress versions.
		 *
		 * Replaces `wpe_wp_agent_abilities_openverse_enabled`, which is still
		 * applied first so existing integrations keep working.
		 *
		 * @since 0.5.0 Renamed from `wpe_wp_agent_abilities_openverse_enabled`.
		 *
		 * @param bool $enabled Whether the Openverse ability should register.
		 */
		$openverse_enabled = (bool) apply_filters(
			'power_coworker_abilities_openverse_enabled',
			(bool) apply_filters( 'wpe_wp_agent_abilities_openverse_enabled', true )
		);
		if ( $openverse_enabled ) {
			$groups[] = new Abilities\Openverse();
		}

		/**
		 * Filter: power_coworker_abilities_plugins_enabled
		 *
		 * Controls whether the plugin inventory, activate and update abilities
		 * are registered. Defaults to true on all WordPress versions. Set to
		 * false to keep agents out of plugin management entirely, regardless of
		 * what the signed-in user's capabilities would otherwise allow.
		 *
		 * @since 0.6.0
		 *
		 * @param bool $enabled Whether the plugin abilities should register.
		 */
		$plugins_enabled = (bool) apply_filters( 'power_coworker_abilities_plugins_enabled', true );
		if ( $plugins_enabled ) {
			$groups[] = new Abilities\Plugins();
		}

		/**
		 * Filter: power_coworker_abilities_site_health_enabled
		 *
		 * Controls whether the Site Health status ability is registered.
		 * Defaults to true on all WordPress versions: core ships no equivalent
		 * ability. Set to false to keep agents out of Site Health entirely,
		 * regardless of what the signed-in user's capabilities would otherwise
		 * allow.
		 *
		 * @since 0.6.0
		 *
		 * @param bool $enabled Whether the Site Health ability should register.
		 */
		$site_health_enabled = (bool) apply_filters( 'power_coworker_abilities_site_health_enabled', true );
		if ( $site_health_enabled ) {
			$groups[] = new Abilities\SiteHealth();
		}

		foreach ( $groups as $group ) {
			$group->register_abilities();
		}
	}
}
