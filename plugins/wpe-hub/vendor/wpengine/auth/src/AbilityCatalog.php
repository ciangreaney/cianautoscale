<?php
/**
 * WordPress Abilities API catalog collection.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Builds deterministic descriptors for registered WordPress abilities.
 *
 * @since 1.8.0
 */
class AbilityCatalog {

	/**
	 * Collect all abilities from the WordPress 7.0 registry.
	 *
	 * @since 1.8.0
	 *
	 * @return array<int, array<string, mixed>> Ability descriptors sorted by name.
	 */
	public static function collect(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}

		$descriptors = array();
		foreach ( wp_get_abilities() as $ability ) {
			$name          = (string) $ability->get_name();
			$descriptors[] = array(
				'name'          => $name,
				'label'         => (string) $ability->get_label(),
				'description'   => (string) $ability->get_description(),
				'category'      => (string) $ability->get_category(),
				'input_schema'  => self::prepare_schema( $ability->get_input_schema() ),
				'output_schema' => self::prepare_schema( $ability->get_output_schema() ),
				'meta'          => $ability->get_meta(),
				'run_url'       => rest_url( sprintf( 'wp-abilities/v1/abilities/%s/run', $name ) ),
			);
		}

		usort(
			$descriptors,
			static function ( array $left, array $right ): int {
				return strcmp( (string) $left['name'], (string) $right['name'] );
			}
		);

		return self::canonicalize( $descriptors );
	}

	/**
	 * Hash a catalog after recursively canonicalizing associative keys.
	 *
	 * @since 1.8.0
	 *
	 * @param array<int, array<string, mixed>> $abilities Ability descriptors.
	 * @return string SHA-256 catalog hash.
	 */
	public static function hash( array $abilities ): string {
		return hash( 'sha256', (string) wp_json_encode( self::canonicalize( $abilities ) ) );
	}

	/**
	 * Prepare a schema exactly as WordPress does for REST clients when possible.
	 *
	 * @param array<string, mixed> $schema Ability schema.
	 * @return array<string, mixed> Client-safe schema.
	 */
	private static function prepare_schema( array $schema ): array {
		if ( function_exists( 'wp_prepare_json_schema_for_client' ) ) {
			return wp_prepare_json_schema_for_client( $schema );
		}

		return $schema;
	}

	/**
	 * Recursively sort associative keys while preserving list order.
	 *
	 * @param array<mixed> $value Array to canonicalize.
	 * @return array<mixed> Canonicalized array.
	 */
	private static function canonicalize( array $value ): array {
		foreach ( $value as $key => $item ) {
			if ( is_array( $item ) ) {
				$value[ $key ] = self::canonicalize( $item );
			}
		}

		if ( ! self::is_list( $value ) ) {
			ksort( $value, SORT_STRING );
		}

		return $value;
	}

	/**
	 * Determine whether an array has sequential integer keys.
	 *
	 * @param array<mixed> $value Array to inspect.
	 * @return bool True for a list.
	 */
	private static function is_list( array $value ): bool {
		if ( array() === $value ) {
			return true;
		}

		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}
}
