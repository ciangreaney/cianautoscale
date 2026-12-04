<?php
/**
 * Registers Power hub REST routes.
 *
 * @package WPE\AI\Power
 */

declare( strict_types=1 );

namespace WPE\AI\Power\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Wires Overview REST controllers on rest_api_init.
 */
class Routes {

	/**
	 * Register all hub REST routes.
	 *
	 * @return void
	 */
	public static function register(): void {
		( new FirstRunRoute() )->register();
		( new ExtensionsRoute() )->register();
	}
}
