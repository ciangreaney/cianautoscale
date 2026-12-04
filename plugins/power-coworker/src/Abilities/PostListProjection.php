<?php
/**
 * Response projection for the Coworker post-type list abilities.
 *
 * An unprojected WordPress REST collection is far too large for an agent: the
 * default page of ten posts carries the rendered body, every ACF field and the
 * full HAL link set, which measured ~156KB (~40k tokens) on a real site. This
 * class supplies the lean default projection applied when the caller asks for
 * no particular fields, drops the HAL links nobody asked for, and refuses a
 * response that is still oversized rather than silently returning a partial set.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostListProjection
 */
class PostListProjection {

	/**
	 * The input key carrying the caller's projection.
	 *
	 * Matches the WordPress REST API's own `_fields` query parameter, which the
	 * REST proxy forwards verbatim to the endpoint.
	 */
	const REQUEST_KEY = '_fields';

	/**
	 * The HAL link set key, returned only when named explicitly in `_fields`.
	 */
	const LINKS_FIELD = '_links';

	/**
	 * Fields returned per item when the caller passes no `_fields`.
	 *
	 * Deliberately omits `content` (the rendered body), `acf` (custom fields)
	 * and `_links` (the HAL link set) — between them they dominate the payload
	 * and an agent listing content almost never needs them.
	 *
	 * @var string[]
	 */
	const DEFAULT_FIELDS = array( 'id', 'title', 'status', 'date', 'slug', 'link', 'excerpt' );

	/**
	 * Ceiling, in bytes of encoded JSON, on a single listing response.
	 *
	 * Roughly 25k tokens. The lean default keeps a full page of 100 items well
	 * under this; the ceiling exists to catch a caller that opts into `content`
	 * or `acf` for a large page, and to tell that caller so instead of
	 * overflowing the context window it is trying to fill.
	 */
	const MAX_RESPONSE_BYTES = 100000;

	/**
	 * The `_fields` projection to send to the REST endpoint for this request.
	 *
	 * An explicit `_fields` from the caller always wins; the lean default only
	 * fills in when none was given. A non-string is treated as omitted.
	 *
	 * @param array<string, mixed> $input Raw ability input.
	 * @return string Comma-separated field list, never empty.
	 */
	public function effective_fields( array $input ): string {
		$requested = $input[ self::REQUEST_KEY ] ?? '';
		$requested = is_string( $requested ) ? trim( $requested ) : '';

		return '' === $requested ? implode( ',', self::DEFAULT_FIELDS ) : $requested;
	}

	/**
	 * Shape a decoded REST collection for return to the model.
	 *
	 * @param array<int|string, mixed> $items  Decoded collection from the REST proxy.
	 * @param string                   $fields The effective `_fields` projection.
	 * @return array<int|string, mixed>|\WP_Error Shaped collection, or WP_Error when it exceeds the ceiling or cannot be encoded.
	 */
	public function shape( array $items, string $fields ) {
		$items = $this->strip_links( $items, $fields );

		$encoded = wp_json_encode( $items );
		if ( ! is_string( $encoded ) ) {
			return $this->encode_failed_error( count( $items ) );
		}

		$bytes = strlen( $encoded );
		if ( $bytes > self::MAX_RESPONSE_BYTES ) {
			return $this->too_large_error( count( $items ), $bytes );
		}

		return $items;
	}

	/**
	 * Remove the HAL link set from each item unless it was asked for.
	 *
	 * `rest_do_request()` already runs `rest_filter_response_fields`. Controllers
	 * still copy HAL links into collection items; unset here so a skipped filter
	 * cannot leak `_links` into the agent context.
	 *
	 * @param array<int|string, mixed> $items  Decoded collection.
	 * @param string                   $fields The effective `_fields` projection.
	 * @return array<int|string, mixed> The collection without `_links`.
	 */
	private function strip_links( array $items, string $fields ): array {
		if ( in_array( self::LINKS_FIELD, $this->parse_fields( $fields ), true ) ) {
			return $items;
		}

		foreach ( $items as $index => $item ) {
			if ( is_array( $item ) ) {
				unset( $items[ $index ][ self::LINKS_FIELD ] );
			}
		}

		return $items;
	}

	/**
	 * Split a comma-separated field list into trimmed, non-empty field names.
	 *
	 * @param string $fields Comma-separated field list.
	 * @return string[] Field names.
	 */
	private function parse_fields( string $fields ): array {
		$names = array();

		foreach ( explode( ',', $fields ) as $field ) {
			$field = trim( $field );
			if ( '' !== $field ) {
				$names[] = $field;
			}
		}

		return $names;
	}

	/**
	 * The encode-failed error, written so the model can recover from it.
	 *
	 * The listing is not returned: handing back a PHP array that JSON cannot
	 * represent would fail again when the Abilities API serialises the result,
	 * with no message the model can act on.
	 *
	 * @param int $count Number of items that could not be encoded.
	 * @return \WP_Error
	 */
	private function encode_failed_error( int $count ): \WP_Error {
		return new \WP_Error(
			'list_response_unencodable',
			__( 'The listing response could not be encoded as JSON, so no items were returned. Retry with a smaller per_page or a narrower _fields projection, or fetch one record with the matching get ability for that post type.', 'power-coworker' ),
			array(
				'items_requested' => $count,
			)
		);
	}

	/**
	 * The over-ceiling error, written so the model can recover from it.
	 *
	 * Nothing is returned in this case: a truncated array is indistinguishable
	 * from the last page of results, so a partial set would read as "there is no
	 * more content" and the tail would be lost silently — the very failure this
	 * ceiling exists to prevent.
	 *
	 * @param int $count Number of items in the oversized response.
	 * @param int $bytes Encoded size of the oversized response.
	 * @return \WP_Error
	 */
	private function too_large_error( int $count, int $bytes ): \WP_Error {
		return new \WP_Error(
			'list_response_too_large',
			sprintf(
				/* translators: 1: number of items requested, 2: encoded response size in bytes, 3: maximum response size in bytes */
				__( 'The %1$d items requested encode to %2$d bytes, over the %3$d byte limit for one listing response, so no items were returned. Fetch full records (content, acf) with the matching get ability for that post type, one item at a time, or retry with a smaller per_page or a narrower _fields projection that omits content and acf.', 'power-coworker' ),
				$count,
				$bytes,
				self::MAX_RESPONSE_BYTES
			),
			array(
				'items_requested'    => $count,
				'response_bytes'     => $bytes,
				'max_response_bytes' => self::MAX_RESPONSE_BYTES,
			)
		);
	}
}
