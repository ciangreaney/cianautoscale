<?php
/**
 * Shared base for Power hub REST controllers.
 *
 * @package WPE\AI\Power
 */

declare( strict_types=1 );

namespace WPE\AI\Power\Rest;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_REST_Response;

/**
 * Common namespace, capability gate, and response helpers.
 */
abstract class Controller {

	/**
	 * REST namespace for hub Overview routes.
	 *
	 * @var string
	 */
	public const REST_NAMESPACE = 'power/v1';

	/**
	 * Capability required for every route.
	 *
	 * @var string
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Permission callback shared by every route.
	 *
	 * @return bool
	 */
	public function check_permission(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * Whether the site currently holds valid platform registration.
	 *
	 * Defers to the wpe-auth-core global so every consumer agrees on what
	 * "connected" means; the function is absent when the auth library has not
	 * loaded, which is itself a disconnected state.
	 *
	 * @return bool
	 */
	protected function is_connected(): bool {
		return function_exists( 'wpe_auth_is_connected' ) && (bool) wpe_auth_is_connected();
	}

	/**
	 * Build a success REST response.
	 *
	 * @param array<string, mixed> $data Response body.
	 * @param int                  $status HTTP status.
	 * @return WP_REST_Response
	 */
	protected function success( array $data = array(), int $status = 200 ): WP_REST_Response {
		return new WP_REST_Response( $data, $status );
	}

	/**
	 * Build an error REST response.
	 *
	 * @param string               $code    Error code.
	 * @param string               $message Human-readable message.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $data    Optional error payload (e.g. stage).
	 * @return WP_Error
	 */
	protected function error(
		string $code,
		string $message,
		int $status = 400,
		array $data = array()
	): WP_Error {
		$data['status'] = $status;

		return new WP_Error( $code, $message, $data );
	}
}
