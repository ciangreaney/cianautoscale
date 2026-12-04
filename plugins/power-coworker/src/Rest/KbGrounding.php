<?php
/**
 * Coworker KB grounding enable flag (REST).
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Rest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WPE\AI\Coworker\KbIndexing;

/**
 * REST route for toggling Coworker KB grounding indexing scope.
 *
 * @since 0.5.0
 */
class KbGrounding extends Controller {

	/**
	 * Register the KB grounding route.
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			'/kb-grounding',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save_grounding' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'args'                => array(
					'enabled' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * POST /kb-grounding — set whether Coworker KB grounding is enabled.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response
	 */
	public function save_grounding( WP_REST_Request $request ): WP_REST_Response {
		$params  = $request->get_json_params();
		$enabled = (bool) ( $params['enabled'] ?? false );
		KbIndexing::instance()->set_enabled( $enabled );

		return new WP_REST_Response(
			array(
				'enabled'    => $enabled,
				'post_types' => $enabled ? KbIndexing::public_post_type_slugs() : array(),
			),
			200
		);
	}
}
