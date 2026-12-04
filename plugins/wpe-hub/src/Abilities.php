<?php
/**
 * Power plugin abilities.
 *
 * @package WPE\AI\Power
 */

declare( strict_types = 1 );

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Registers administrator operations exposed through the Abilities API.
 *
 * @since 0.16.2
 */
class Abilities {

	/**
	 * Ability category slug.
	 */
	const CATEGORY = 'power';

	/**
	 * Register Abilities API hooks.
	 *
	 * @since 0.16.2
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Register the Power ability category.
	 *
	 * @since 0.16.2
	 *
	 * @return void
	 */
	public function register_category(): void {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		if ( function_exists( 'wp_has_ability_category' ) && wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Power', 'power' ),
				'description' => __( 'WP Engine platform connection operations.', 'power' ),
			)
		);
	}

	/**
	 * Register Power abilities.
	 *
	 * @since 0.16.2
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'power/sync-abilities',
			array(
				'label'               => __( 'Sync abilities', 'power' ),
				'description'         => __( 'Force the current WordPress ability catalog to synchronize with WP Engine. Use after changing plugins, themes, WordPress core, or permalink settings when an immediate catalog refresh is required.', 'power' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => (object) array(),
					'default'    => (object) array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'count'     => array( 'type' => 'integer' ),
						'synced_at' => array( 'type' => 'string' ),
					),
					'required'   => array( 'count', 'synced_at' ),
				),
				'execute_callback'    => array( $this, 'sync_abilities' ),
				'permission_callback' => array( $this, 'can_sync' ),
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
					'mcp'          => array( 'public' => true ),
				),
			)
		);
	}

	/**
	 * Check whether the current user may force a catalog synchronization.
	 *
	 * @since 0.16.2
	 *
	 * @return bool True for administrators.
	 */
	public function can_sync(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Force an ability catalog push.
	 *
	 * @since 0.16.2
	 *
	 * @return array{count: int, synced_at: string}|\WP_Error Sync result, or WP_Error.
	 */
	public function sync_abilities() {
		$result = wpe_auth_force_ability_sync();
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array(
			'count'     => (int) $result['abilities_count'],
			'synced_at' => (string) $result['abilities_synced_at'],
		);
	}
}
