<?php
/**
 * REST route for completing the Overview first-run flow.
 *
 * @package WPE\AI\Power
 */

declare( strict_types=1 );

namespace WPE\AI\Power\Rest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Response;
use WPE\AI\Power\FirstRun;

/**
 * POST /power/v1/first-run/complete
 */
class FirstRunRoute extends Controller {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/first-run/complete',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'complete' ),
				'permission_callback' => array( $this, 'check_permission' ),
			)
		);
	}

	/**
	 * Mark first-run complete for the site.
	 *
	 * First-run is connection-scoped, so completing it only means something
	 * while the site is connected. Accepting it from a disconnected site would
	 * let a direct REST call burn the one-time onboarding before the site ever
	 * reaches the screen it describes.
	 *
	 * @return WP_REST_Response|\WP_Error
	 */
	public function complete() {
		if ( ! $this->is_connected() ) {
			return $this->error(
				'power_not_connected',
				__( 'Connect this site to WP Engine before completing setup.', 'power' ),
				409
			);
		}

		FirstRun::mark_completed();

		return $this->success( array( 'completed' => true ) );
	}
}
