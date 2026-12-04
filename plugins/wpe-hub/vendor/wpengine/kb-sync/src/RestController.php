<?php
/**
 * REST API backing the KB Settings admin page.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;
use WP_REST_Response;
use WPE\AI\KnowledgeBase\Sync\Plugin as SyncPlugin;

/**
 * Registers the `wpe-kb/v1` REST routes the React settings page consumes.
 *
 * All routes require the `manage_options` capability; WordPress verifies the
 * REST nonce for cookie-authenticated admin requests.
 *
 * @since 0.1.0
 */
class RestController {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	const NAMESPACE = 'wpe-kb/v1';

	/**
	 * Capability required for every route.
	 *
	 * @var string
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings service.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register all routes.
	 *
	 * @return void
	 */
	public function register(): void {
		$permission = array( $this, 'check_permission' );

		register_rest_route(
			self::NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_settings' ),
					'permission_callback' => $permission,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_settings' ),
					'permission_callback' => $permission,
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => $permission,
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/sync',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'post_sync' ),
				'permission_callback' => $permission,
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/empty',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'post_empty' ),
				'permission_callback' => $permission,
			)
		);

		if ( self::is_debug() ) {
			register_rest_route(
				self::NAMESPACE,
				'/debug',
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_debug' ),
					'permission_callback' => $permission,
				)
			);

			register_rest_route(
				self::NAMESPACE,
				'/reset',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'post_reset' ),
					'permission_callback' => $permission,
				)
			);

			register_rest_route(
				self::NAMESPACE,
				'/search',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'post_search' ),
					'permission_callback' => $permission,
				)
			);

			register_rest_route(
				self::NAMESPACE,
				'/clear-collections',
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'post_clear_collections' ),
					'permission_callback' => $permission,
				)
			);

			register_rest_route(
				self::NAMESPACE,
				'/collections',
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_collections' ),
					'permission_callback' => $permission,
				)
			);
		}
	}

	/**
	 * Whether the Hub debug flag is enabled.
	 *
	 * @return bool
	 */
	public static function is_debug(): bool {
		return defined( 'WPE_HUB_DEBUG' ) && WPE_HUB_DEBUG;
	}

	/**
	 * Capability gate for every route.
	 *
	 * @return bool
	 */
	public function check_permission(): bool {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * GET /debug — full Knowledge Base state (only when WPE_HUB_DEBUG is on).
	 *
	 * @return WP_REST_Response
	 */
	public function get_debug(): WP_REST_Response {
		return new WP_REST_Response( $this->settings->debug(), 200 );
	}

	/**
	 * POST /reset — delete the collection and reset all Knowledge Base
	 * configuration (debug builds only). Returns the post-reset settings payload.
	 *
	 * @return WP_REST_Response
	 */
	public function post_reset(): WP_REST_Response {
		return new WP_REST_Response( $this->settings->reset(), 200 );
	}

	/**
	 * POST /clear-collections — delete EVERY collection in the site's project
	 * (debug builds only), not just this site's own. Destructive; used to recover
	 * a project whose collections have drifted. Returns the post-clear settings.
	 *
	 * @return WP_REST_Response
	 */
	public function post_clear_collections(): WP_REST_Response {
		return new WP_REST_Response( $this->settings->clear_project_collections(), 200 );
	}

	/**
	 * GET /collections — the raw collections list the gateway returns for this
	 * project (debug builds only), envelope untouched, for diagnosing drift.
	 *
	 * @return WP_REST_Response
	 */
	public function get_collections(): WP_REST_Response {
		return new WP_REST_Response( $this->settings->raw_collections(), 200 );
	}

	/**
	 * POST /search — run a search against the bound collection (debug builds only).
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response
	 */
	public function post_search( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_json_params();
		$query  = is_array( $params ) && isset( $params['query'] ) ? (string) $params['query'] : '';

		return new WP_REST_Response( $this->settings->search( $query ), 200 );
	}

	/**
	 * GET /settings — current settings payload.
	 *
	 * @return WP_REST_Response
	 */
	public function get_settings(): WP_REST_Response {
		return new WP_REST_Response( $this->settings->get(), 200 );
	}

	/**
	 * POST /settings — persist the enabled toggle and reconcile indexing.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response
	 */
	public function save_settings( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_json_params();

		if ( ! is_array( $params ) ) {
			$params = array();
		}

		return new WP_REST_Response( $this->settings->save( $params ), 200 );
	}

	/**
	 * GET /status — current sync status (polling target).
	 *
	 * Read-only: it never advances a batch. A watcher that needs the sync to keep
	 * moving must POST /sync instead; this route will not advance it.
	 *
	 * @return WP_REST_Response
	 */
	public function get_status(): WP_REST_Response {
		return new WP_REST_Response( $this->status(), 200 );
	}

	/**
	 * POST /sync — advance one batch, or (with {"start": true}) begin a sync.
	 *
	 * The React app polls this while a sync runs to drive batches from the
	 * browser; those polls must only advance, never start, so a poll that races a
	 * just-finished sync cannot restart it. Beginning a fresh sync is an explicit
	 * action, signalled by a {"start": true} body.
	 *
	 * @param WP_REST_Request $request The request.
	 *
	 * @return WP_REST_Response
	 */
	public function post_sync( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_json_params();
		$start  = is_array( $params ) && ! empty( $params['start'] );

		// continue_only is the inverse of an explicit start request.
		do_action( 'wpe/knowledgebase/trigger_index', true, ! $start );

		return new WP_REST_Response( $this->status(), 200 );
	}

	/**
	 * POST /empty — delete all indexed content.
	 *
	 * @return WP_REST_Response
	 */
	public function post_empty(): WP_REST_Response {
		do_action( 'wpe/knowledgebase/empty', 'all' );

		return new WP_REST_Response( $this->settings->get(), 200 );
	}

	/**
	 * Current sync status as an array.
	 *
	 * @return array<string, int|string>
	 */
	private function status(): array {
		return SyncPlugin::instance()->sync_engine()->status()->to_array();
	}
}
