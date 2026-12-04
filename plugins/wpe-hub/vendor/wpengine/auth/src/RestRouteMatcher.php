<?php
/**
 * Replicates WordPress core's REST route resolution for the two
 * gateway-allow-listed abilities routes.
 *
 * The determine_current_user hook fires *before* WP_REST_Server::dispatch() runs
 * route matching, so at authentication time the WP_REST_Request (or, for a
 * raw HTTP request, $_SERVER) carries only the raw URL path — no matched
 * registered-route pattern is available yet. The verifier must therefore
 * perform its own route matching, reproducing core's actual resolution
 * exactly (including known WP REST auth-bypass shapes: method override,
 * plain-permalink ?rest_route=, and the run/list ambiguity for slash-
 * containing ability names), rather than reading a "resolved route" core
 * has not yet computed.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class RestRouteMatcher
 */
class RestRouteMatcher {

	/**
	 * Ability name pattern, matching core's
	 * class-wp-rest-abilities-v1-*-controller.php exactly: letters, digits,
	 * hyphens, and slashes.
	 *
	 * @var string
	 */
	const NAME_CHARS = 'a-zA-Z0-9\-\/';

	/**
	 * Result type constant for a run-route match.
	 *
	 * @var string
	 */
	const TYPE_RUN = 'run';

	/**
	 * Result type constant for a list-route match (collection or single-ability).
	 *
	 * @var string
	 */
	const TYPE_LIST = 'list';

	/**
	 * Resolve the effective REST route for the current request and match it
	 * against the two gateway-allow-listed abilities routes.
	 *
	 * Returns null (never a WP_Error) when the request does not target an
	 * allow-listed route — this is the explicit "pass through unchanged"
	 * contract, not an error condition. A gateway JWT presented
	 * against any other route must have zero effect.
	 *
	 * @return array{type: string, name: string}|null
	 */
	public function match() {
		$path = $this->resolve_path();

		if ( null === $path ) {
			return null;
		}

		// The outer wp-json/batch/v1 request is rejected regardless of what
		// its sub-requests target — batch expansion happens at dispatch,
		// after determine_current_user has already run, so the verifier
		// cannot see (or trust) the sub-request routes at all.
		if ( 0 === strpos( $path, '/batch/v1' ) ) {
			return null;
		}

		// Explicitly excluded even though it looks similar: core's dedicated
		// category taxonomy endpoint is not part of this allow-list.
		if ( 0 === strpos( $path, '/wp-abilities/v1/categories' ) ) {
			return null;
		}

		// Run is checked first, matching core's actual dispatch order: core
		// registers the run controller before the list controller, and
		// WP_REST_Server::match_request_to_handler() returns the first
		// matching route in registration order (not sorted by specificity).
		// A URL like /wp-abilities/v1/abilities/foo/run matches both the
		// greedy list pattern (name="foo/run") and the non-greedy run
		// pattern (name="foo") — core dispatches it to run, so this must too.
		$run_name = $this->match_run( $path );

		if ( null !== $run_name ) {
			return array(
				'type' => self::TYPE_RUN,
				'name' => $run_name,
			);
		}

		$list_name = $this->match_list( $path );

		if ( null !== $list_name ) {
			return array(
				'type' => self::TYPE_LIST,
				'name' => $list_name,
			);
		}

		return null;
	}

	/**
	 * Match the run route: /wp-abilities/v1/abilities/{name}/run, all HTTP
	 * methods (core registers this with WP_REST_Server::ALLMETHODS, not a
	 * single verb, since routes are registered before any ability's
	 * destructive/idempotent/readonly annotations are known). {name} is
	 * matched non-greedily so a trailing "/run" is never swallowed into it.
	 *
	 * @param string $path Resolved request path.
	 *
	 * @return string|null Ability name, or null if the path does not match.
	 */
	private function match_run( string $path ) {
		$pattern = '#^/wp-abilities/v1/abilities/(?P<name>[' . self::NAME_CHARS . ']+?)/run$#';

		if ( 1 === preg_match( $pattern, $path, $matches ) ) {
			return $matches['name'];
		}

		return null;
	}

	/**
	 * Match the list route: /wp-abilities/v1/abilities or
	 * /wp-abilities/v1/abilities/{name} (greedy — a trailing "/run" segment
	 * is only reachable here when match_run() didn't already claim it, i.e.
	 * for a genuine single-ability lookup, not the run action).
	 *
	 * @param string $path Resolved request path.
	 *
	 * @return string|null Ability name, '' for the bare collection route, or
	 *                     null when the path is not a list route at all.
	 */
	private function match_list( string $path ) {
		if ( '/wp-abilities/v1/abilities' === $path ) {
			return '';
		}

		$pattern = '#^/wp-abilities/v1/abilities/(?P<name>[' . self::NAME_CHARS . ']+)$#';

		if ( 1 === preg_match( $pattern, $path, $matches ) ) {
			return $matches['name'];
		}

		return null;
	}

	/**
	 * Resolve the effective REST route path for the current request from
	 * either the REQUEST_URI path or the `rest_route` query parameter (the
	 * plain-permalink form every site without pretty permalinks uses),
	 * normalizing the site's REST URL prefix and any method-override
	 * expression of the route. Returns null if no REST route is present at
	 * all.
	 *
	 * @return string|null Normalized path (leading slash, no query string), or null.
	 */
	private function resolve_path() {
		// Plain-permalink form carries the route entirely outside the URL
		// path — omitting this either silently breaks the feature on sites
		// without pretty permalinks, or leaves a second, unpoliced way to
		// express the same route.
		if ( isset( $_GET['rest_route'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only route resolution, not a state-changing action.
			$route = sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

			// $_GET values are already percent-decoded once by PHP's query
			// parser — decoding again would desync from core for doubly-encoded
			// ability-name segments (e.g. %252F on the wire → %2F here).
			return $this->normalize_path( $route, false );
		}

		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}

		$request_uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		$path        = (string) wp_parse_url( $request_uri, PHP_URL_PATH );

		$prefix = '/' . trim( rest_get_url_prefix(), '/' );

		if ( 0 !== strpos( $path, $prefix ) ) {
			// Not a REST request at all (e.g. rewritten permalinks disabled
			// and no rest_route param either) — nothing to match.
			return null;
		}

		$path = substr( $path, strlen( $prefix ) );

		return $this->normalize_path( $path, true );
	}

	/**
	 * Normalize a resolved path: ensure a single leading slash, strip a
	 * trailing slash, and optionally rawurldecode percent-encoded segments
	 * (e.g. an ability name's slash sent as %2F on the wire) so route
	 * matching operates on the logical path, not its wire encoding.
	 *
	 * @param string $path                  Raw path segment.
	 * @param bool   $decode_percent_encoding Whether to rawurldecode (true for
	 *                                        REQUEST_URI; false for rest_route,
	 *                                        which PHP already decoded once).
	 *
	 * @return string
	 */
	private function normalize_path( string $path, bool $decode_percent_encoding = true ): string {
		$decoded = $decode_percent_encoding ? rawurldecode( $path ) : $path;
		$decoded = '/' . ltrim( $decoded, '/' );

		if ( strlen( $decoded ) > 1 && '/' === substr( $decoded, -1 ) ) {
			$decoded = rtrim( $decoded, '/' );
		}

		return $decoded;
	}

	/**
	 * Resolve the effective HTTP method for the current request, reproducing
	 * WordPress core's method-override precedence EXACTLY (see
	 * WP_REST_Server::serve_request()): the `$_GET['_method']` query parameter
	 * takes precedence and is applied regardless of the underlying verb, then
	 * the `X-HTTP-Method-Override` header. Core reads `_method` only from the
	 * query string, never the body. This parity is required so the method fed
	 * into payload_hash agrees with the verb core will actually dispatch —
	 * diverging (checking the header first, or gating `_method` to POST only)
	 * would let a replayed token resolve to one verb here while core dispatches
	 * another, defeating the payload_hash cross-verb binding.
	 *
	 * @return string Uppercase HTTP method.
	 */
	public function resolve_method(): string {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only method resolution mirroring core's own override handling.
		if ( isset( $_GET['_method'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return strtoupper( sanitize_text_field( wp_unslash( $_GET['_method'] ) ) );
		}

		if ( isset( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) {
			return strtoupper( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] ) ) );
		}

		return $method;
	}
}
