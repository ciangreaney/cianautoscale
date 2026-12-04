<?php
/**
 * HTTP transport for {@see RestClient}.
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Builds authenticated gateway requests and maps responses to arrays or WP_Error.
 */
final class RestClientTransport {

	/**
	 * Lowest 2xx status treated as success.
	 *
	 * @var int
	 */
	private const HTTP_OK = 200;

	/**
	 * First status above the 2xx success range.
	 *
	 * @var int
	 */
	private const HTTP_MULTIPLE_CHOICES = 300;

	/**
	 * Optional gateway base URL override (used in tests). Null resolves at runtime.
	 *
	 * @var string|null
	 */
	private $gateway_url;

	/**
	 * Optional User-Agent override. Null builds one from the library slug/version.
	 *
	 * @var string|null
	 */
	private $user_agent;

	/**
	 * Constructor.
	 *
	 * @param string|null $gateway_url Optional gateway base URL.
	 * @param string|null $user_agent  Optional User-Agent string.
	 */
	public function __construct( ?string $gateway_url = null, ?string $user_agent = null ) {
		$this->gateway_url = $gateway_url;
		$this->user_agent  = $user_agent;
	}

	/**
	 * Build and dispatch an authenticated request, mapping the response.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $path    Path beneath the gateway base URL.
	 * @param array<string, mixed>|null $body    Optional JSON body.
	 * @param int                       $timeout Request timeout in seconds.
	 *
	 * @return array<string, mixed>|WP_Error Decoded body on 2xx, WP_Error otherwise.
	 */
	public function request( string $method, string $path, ?array $body, int $timeout ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( ! function_exists( 'wpe_auth_api_request' ) ) {
			return new WP_Error(
				'wpe_agents_auth_unavailable',
				__( 'The WP Engine connection library is unavailable.', 'wpe-agents' )
			);
		}

		$base = $this->base_url();

		if ( '' === $base ) {
			return new WP_Error(
				'wpe_agents_no_gateway',
				__( 'The AI gateway URL is not configured.', 'wpe-agents' )
			);
		}

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'Content-Type' => 'application/json',
				'User-Agent'   => $this->user_agent(),
			),
		);

		if ( null !== $body ) {
			$encoded = wp_json_encode( $body );

			if ( false === $encoded ) {
				return new WP_Error(
					'wpe_agents_encode_error',
					__( 'Failed to encode the request body as JSON.', 'wpe-agents' )
				);
			}

			$args['body'] = $encoded;
		}

		return $this->interpret( wpe_auth_api_request( $base . $path, $args ) );
	}

	/**
	 * Map a wpe_auth_api_request() result to a body array or WP_Error.
	 *
	 * @param array<string, mixed>|WP_Error $response The raw request result.
	 *
	 * @return array<string, mixed>|WP_Error Decoded body on 2xx, WP_Error otherwise.
	 */
	private function interpret( $response ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = isset( $response['status'] ) ? (int) $response['status'] : 0;
		$body   = isset( $response['body'] ) ? $response['body'] : null;

		if ( $status < self::HTTP_OK || $status >= self::HTTP_MULTIPLE_CHOICES ) {
			return $this->http_error( $status, $body );
		}

		return is_array( $body ) ? $body : array();
	}

	/**
	 * Build the WP_Error for a non-2xx gateway response.
	 *
	 * @param int   $status HTTP status code.
	 * @param mixed $body   Decoded response body (may be non-array).
	 *
	 * @return WP_Error
	 */
	private function http_error( int $status, $body ): WP_Error {
		$error = ( is_array( $body ) && isset( $body['error'] ) && is_array( $body['error'] ) ) ? $body['error'] : array();

		$detail       = self::error_string( $error, 'message' );
		$gateway_code = self::error_string( $error, 'code' );
		$request_id   = self::error_string( $error, 'request_id' );

		$message = '' !== $detail
			? sprintf(
				/* translators: 1: HTTP status code, 2: gateway error message. */
				__( 'Agent request failed (HTTP %1$d): %2$s', 'wpe-agents' ),
				$status,
				$detail
			)
			: sprintf(
				/* translators: %d: HTTP status code. */
				__( 'Agent request failed (HTTP %d).', 'wpe-agents' ),
				$status
			);

		return new WP_Error(
			'wpe_agents_http_error',
			$message,
			array(
				'status'       => $status,
				'detail'       => $detail,
				'gateway_code' => $gateway_code,
				'request_id'   => $request_id,
			)
		);
	}

	/**
	 * Read a string field from a decoded error envelope, or '' when absent.
	 *
	 * @param array<string, mixed> $error Error envelope.
	 * @param string               $key   Field name.
	 *
	 * @return string
	 */
	private static function error_string( array $error, string $key ): string {
		return ( isset( $error[ $key ] ) && is_string( $error[ $key ] ) ) ? $error[ $key ] : '';
	}

	/**
	 * Resolve the gateway base URL without a trailing slash.
	 *
	 * @return string Base URL, or empty string when unavailable.
	 */
	private function base_url(): string {
		if ( null !== $this->gateway_url ) {
			return rtrim( $this->gateway_url, '/' );
		}

		if ( class_exists( '\WpeAuthCore' ) ) {
			return rtrim( (string) \WpeAuthCore::gateway_url(), '/' );
		}

		return '';
	}

	/**
	 * Resolve the User-Agent string for gateway requests.
	 *
	 * @return string User-Agent value.
	 */
	private function user_agent(): string {
		if ( null !== $this->user_agent ) {
			return $this->user_agent;
		}

		if ( function_exists( 'wpe_auth_build_user_agent' ) ) {
			$version = defined( 'WPE_AGENTS_VERSION' ) ? (string) WPE_AGENTS_VERSION : '0.0.0';

			return wpe_auth_build_user_agent( 'wpe-agents', $version );
		}

		return 'wpe-agents';
	}
}
