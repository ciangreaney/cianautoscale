<?php
/**
 * REST routes for extension install / activate / deactivate from Overview.
 *
 * @package WPE\AI\Power
 */

declare( strict_types=1 );

namespace WPE\AI\Power\Rest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WPE\AI\Power\DebugPanel;
use WPE\AI\Power\Extensions as HubExtensions;
use WPE\AI\Power\PluginActions;

/**
 * Extension lifecycle routes under /extensions/{slug}/…
 */
class ExtensionsRoute extends Controller {

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register(): void {
		$permission = array( $this, 'check_permission' );

		foreach ( array( 'install', 'activate', 'deactivate' ) as $action ) {
			register_rest_route(
				self::REST_NAMESPACE,
				'/extensions/(?P<slug>[a-z0-9-]+)/' . $action,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $action ),
					'permission_callback' => $permission,
					'args'                => array(
						'slug' => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_key',
						),
					),
				)
			);
		}
	}

	/**
	 * Install and activate an extension.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function install( WP_REST_Request $request ) {
		// Both capabilities: `install_and_activate()` activates the plugin it
		// installed, so `install_plugins` alone would let a custom role activate
		// without holding `activate_plugins`.
		if ( ! current_user_can( 'install_plugins' ) || ! current_user_can( 'activate_plugins' ) ) {
			return $this->error(
				'power_forbidden',
				__( 'You are not allowed to install plugins.', 'power' ),
				403
			);
		}

		$slug = $this->validated_slug( (string) $request->get_param( 'slug' ) );
		if ( '' === $slug ) {
			return $this->error(
				'power_invalid_slug',
				__( 'That plugin cannot be installed automatically.', 'power' ),
				400
			);
		}

		$result = PluginActions::install_and_activate( $slug );
		if ( is_wp_error( $result ) ) {
			$error_data = array();
			$data       = $result->get_error_data();
			if ( is_array( $data ) && isset( $data['stage'] ) && is_string( $data['stage'] ) ) {
				$error_data['stage'] = $data['stage'];
			}

			return $this->error(
				'power_install_failed',
				$result->get_error_message(),
				500,
				$error_data
			);
		}

		return $this->success( $this->extension_state( $slug ) );
	}

	/**
	 * Activate an installed extension.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function activate( WP_REST_Request $request ) {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return $this->error(
				'power_forbidden',
				__( 'You are not allowed to activate plugins.', 'power' ),
				403
			);
		}

		$slug = $this->validated_slug( (string) $request->get_param( 'slug' ) );
		if ( '' === $slug ) {
			return $this->error(
				'power_invalid_slug',
				__( 'That plugin cannot be activated.', 'power' ),
				400
			);
		}

		PluginActions::require_plugin_api();
		$result = activate_plugin( HubExtensions::plugin_basename( $slug ) );
		if ( is_wp_error( $result ) ) {
			return $this->error(
				'power_activate_failed',
				$result->get_error_message(),
				500
			);
		}

		return $this->success( $this->extension_state( $slug ) );
	}

	/**
	 * Deactivate an extension.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|\WP_Error
	 */
	public function deactivate( WP_REST_Request $request ) {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return $this->error(
				'power_forbidden',
				__( 'You are not allowed to deactivate plugins.', 'power' ),
				403
			);
		}

		$slug = $this->validated_slug( (string) $request->get_param( 'slug' ) );
		if ( '' === $slug ) {
			return $this->error(
				'power_invalid_slug',
				__( 'That plugin cannot be deactivated.', 'power' ),
				400
			);
		}

		PluginActions::require_plugin_api();
		deactivate_plugins( HubExtensions::plugin_basename( $slug ) );

		return $this->success( $this->extension_state( $slug ) );
	}

	/**
	 * Current discovery status for the Overview UI after a lifecycle action.
	 *
	 * @param string $slug Extension directory slug.
	 * @return array{slug: string, status: string, adminUrl: string}
	 */
	private function extension_state( string $slug ): array {
		return array(
			'slug'     => $slug,
			'status'   => HubExtensions::status( $slug ),
			'adminUrl' => HubExtensions::admin_page_url( $slug ),
		);
	}

	/**
	 * Validate an extension slug against the hub allowlist.
	 *
	 * @param string $slug Requested slug.
	 * @return string Valid slug or empty when invalid.
	 */
	private function validated_slug( string $slug ): string {
		if ( '' === $slug || ! array_key_exists( $slug, HubExtensions::extension_pages() ) ) {
			return '';
		}

		if ( 'power-labs' === $slug && ! DebugPanel::is_debug_flag_enabled() ) {
			return '';
		}

		return $slug;
	}
}
