<?php
/**
 * Abstract base class for WP Agent ability groups.
 *
 * Provides common utilities: Abilities API availability checks, a wrapper
 * around wp_register_ability(), REST request proxying, and a WordPress version
 * gate helper. Concrete groups extend this and implement register_abilities().
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Class AbstractAbilityGroup
 *
 * Shared foundation for WP Agent ability groups.
 */
abstract class AbstractAbilityGroup {

	/**
	 * Register abilities for this group.
	 *
	 * Implementations must be idempotent — DefaultAbilities guards against
	 * double-registration at the orchestrator level, but individual groups
	 * should not assume they are called only once per request.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	abstract public function register_abilities(): void;

	/**
	 * Whether the WordPress Abilities API is available (WordPress 7.0+).
	 *
	 * @return bool
	 */
	protected function is_abilities_api_available(): bool {
		return function_exists( 'wp_register_ability' );
	}

	/**
	 * Whether the current WordPress version is below the given version string.
	 *
	 * Used to gate abilities that overlap with native WordPress functionality
	 * in future releases (e.g. post CRUD in WP 7.2+).
	 *
	 * @param string $version Version string to compare against, e.g. '7.2-alpha'.
	 * @return bool True when the running WordPress is older than $version.
	 */
	protected function is_wp_below( string $version ): bool {
		return version_compare( get_bloginfo( 'version' ), $version, '<' );
	}

	/**
	 * Register an ability, defaulting meta.mcp.public to false.
	 *
	 * WP Agent abilities are not exposed to MCP consumers by default — they are
	 * WP-Agent-only for now. The agent loop resolves abilities via
	 * wp_get_abilities() and does not consult meta.mcp.public, so this default
	 * has no effect on in-agent use. A concrete group may opt an ability in
	 * by setting meta.mcp.public => true explicitly.
	 *
	 * The execute callback is wrapped by AbilityErrorGuard so a Throwable
	 * escaping it becomes a structured WP_Error rather than a REST-layer
	 * failure the agent can only read as prose. Every group registering
	 * through this method gets that for free; a group calling
	 * wp_register_ability() directly must wrap its own callback.
	 *
	 * @param string $id           Namespaced ability ID, e.g. 'power-coworker/list-posts'.
	 * @param array  $ability_args Ability arguments passed to wp_register_ability().
	 * @return object|null Registered ability object, or null when the API is unavailable.
	 */
	protected function register_ability( string $id, array $ability_args ): ?object {
		if ( ! $this->is_abilities_api_available() ) {
			return null;
		}

		if ( isset( $ability_args['execute_callback'] ) && is_callable( $ability_args['execute_callback'] ) ) {
			$ability_args['execute_callback'] = AbilityErrorGuard::wrap( $id, $ability_args['execute_callback'] );
		}

		if ( ! isset( $ability_args['meta'] ) ) {
			$ability_args['meta'] = array();
		}
		if ( ! isset( $ability_args['meta']['mcp'] ) ) {
			$ability_args['meta']['mcp'] = array();
		}
		if ( ! isset( $ability_args['meta']['mcp']['public'] ) ) {
			$ability_args['meta']['mcp']['public'] = false;
		}

		if ( isset( $ability_args['input_schema'] ) && is_array( $ability_args['input_schema'] ) ) {
			$ability_args['input_schema'] = $this->allow_empty_input( $ability_args['input_schema'] );
		}

		return wp_register_ability( $id, $ability_args );
	}

	/**
	 * Collection GET header WordPress sets to the exact match count.
	 *
	 * @var string
	 */
	const REST_HEADER_TOTAL = 'x-wp-total';

	/**
	 * Collection GET header WordPress sets to the number of result pages.
	 *
	 * @var string
	 */
	const REST_HEADER_TOTAL_PAGES = 'x-wp-totalpages';

	/**
	 * Let an input schema that requires nothing accept an empty input.
	 *
	 * An ability whose schema lists nothing in `required` may legitimately be
	 * called with no arguments — "list my posts" and "describe this site" send
	 * none. The Abilities API runs readonly/idempotent abilities over GET with
	 * no `input` query parameter, which arrives as null, and core validates that
	 * null against `type: object` before the ability ever runs, failing with
	 * "input is not of type object". Declaring an empty-object default makes
	 * core's input normalisation coerce a null or absent input to `{}` first.
	 *
	 * An empty `properties` map is cast to an object for a separate reason: an
	 * empty PHP array serialises to JSON `[]`, which model providers reject
	 * where they expect a `properties` dictionary. A populated map already
	 * serialises as an object and is left untouched.
	 *
	 * Schemas that declare a required property are left alone — calling those
	 * with no arguments is genuinely invalid, and the caller should be told so.
	 *
	 * @since 0.5.0
	 *
	 * @param array<string, mixed> $schema Ability input schema.
	 * @return array<string, mixed> The schema, guarded when it requires nothing.
	 */
	private function allow_empty_input( array $schema ): array {
		if ( 'object' !== ( $schema['type'] ?? '' ) || ! empty( $schema['required'] ) ) {
			return $schema;
		}

		if ( ! array_key_exists( 'default', $schema ) ) {
			$schema['default'] = (object) array();
		}

		if ( isset( $schema['properties'] ) && array() === $schema['properties'] ) {
			$schema['properties'] = (object) array();
		}

		return $schema;
	}

	/**
	 * Proxy a request to a WordPress REST API endpoint via rest_do_request().
	 *
	 * @param string   $method   HTTP method (GET, POST, PUT, DELETE, PATCH).
	 * @param string   $endpoint REST endpoint path, e.g. '/wp/v2/posts'.
	 * @param array    $input    Request parameters.
	 * @param int|null $item_id  Optional item ID appended to the endpoint path.
	 * @return array|\WP_Error Decoded response data, or WP_Error on failure.
	 */
	protected function execute_rest_request( string $method, string $endpoint, array $input = array(), ?int $item_id = null ) {
		$response = $this->dispatch_rest_request( $method, $endpoint, $input, $item_id );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return $response->get_data();
	}

	/**
	 * Proxy a REST collection GET, keeping the pagination totals WordPress puts
	 * on X-WP-Total / X-WP-TotalPages. execute_rest_request() drops those
	 * headers, so a list ability that used it could only count by paging.
	 *
	 * @param string $endpoint REST collection path, e.g. '/wp/v2/posts'.
	 * @param array  $input    Query parameters.
	 * @return array{items: array, total: int, total_pages: int}|\WP_Error
	 */
	protected function execute_collection_request( string $endpoint, array $input = array() ) {
		$response = $this->dispatch_rest_request( 'GET', $endpoint, $input, null );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$items = $response->get_data();
		if ( ! is_array( $items ) ) {
			$items = array();
		}

		$headers     = $response->get_headers();
		$item_count  = count( $items );
		$total_pages = 0 === $item_count ? 0 : 1;

		return array(
			'items'       => $items,
			'total'       => $this->rest_header_int( $headers, self::REST_HEADER_TOTAL, $item_count ),
			'total_pages' => $this->rest_header_int( $headers, self::REST_HEADER_TOTAL_PAGES, $total_pages ),
		);
	}

	/**
	 * Dispatch a REST request and return the response, or a WP_Error on failure.
	 *
	 * @param string   $method   HTTP method.
	 * @param string   $endpoint REST endpoint path.
	 * @param array    $input    Request parameters.
	 * @param int|null $item_id  Optional item ID appended to the endpoint path.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function dispatch_rest_request( string $method, string $endpoint, array $input, ?int $item_id ) {
		if ( null !== $item_id ) {
			$endpoint .= '/' . $item_id;
		}

		$request = new \WP_REST_Request( $method, $endpoint );

		foreach ( $input as $key => $value ) {
			if ( 'id' === $key && null !== $item_id ) {
				continue;
			}
			$request->set_param( $key, $value );
		}

		$response = rest_do_request( $request );

		// rest_do_request()'s @return is WP_REST_Response, but a rest_pre_dispatch
		// filter may short-circuit with a WP_Error (third-party plugins do this),
		// which would fatal on is_error() below. Guard defensively — PHPStan can't
		// see the filter path, so the matching ignore lives in wordpress/phpstan-base.neon.
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( $response->is_error() ) {
			return $response->as_error();
		}

		return $response;
	}

	/**
	 * Read a non-negative integer from a REST response header map.
	 *
	 * WP_HTTP_Response::header() stores keys as given (e.g. X-WP-Total), not
	 * lowercased. Compare names case-insensitively.
	 *
	 * @param array  $headers  Header map from WP_REST_Response::get_headers().
	 * @param string $name     Header name (any case).
	 * @param int    $fallback Value when the header is absent or not numeric.
	 * @return int
	 */
	private function rest_header_int( array $headers, string $name, int $fallback ): int {
		$want = strtolower( $name );

		foreach ( $headers as $key => $value ) {
			if ( strtolower( (string) $key ) !== $want ) {
				continue;
			}

			if ( ! is_scalar( $value ) || ! is_numeric( $value ) ) {
				return $fallback;
			}

			return (int) $value;
		}

		return $fallback;
	}
}
