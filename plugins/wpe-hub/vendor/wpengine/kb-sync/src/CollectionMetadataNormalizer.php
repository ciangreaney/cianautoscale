<?php
/**
 * Normalises collection metadata payloads for stable comparisons.
 *
 * @package WPE\AI\KbSync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Key-sorts metadata at every level so gateway round-trips compare by content.
 */
final class CollectionMetadataNormalizer {

	/**
	 * Recursively sort keys at every level so metadata comparisons are order-insensitive.
	 *
	 * @param array<string, mixed> $metadata Metadata payload.
	 *
	 * @return array<string, mixed> Normalised payload.
	 */
	public static function normalize( array $metadata ): array {
		$normalized = self::canonicalize( $metadata );

		return is_array( $normalized ) ? $normalized : array();
	}

	/**
	 * Recursively key-sort every associative level of a decoded metadata value.
	 *
	 * @param mixed $value Metadata value at any depth.
	 *
	 * @return mixed Value with all nested arrays key-sorted.
	 */
	public static function canonicalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$out = array();
		foreach ( $value as $key => $item ) {
			$out[ $key ] = self::canonicalize( $item );
		}
		ksort( $out );

		return $out;
	}
}
