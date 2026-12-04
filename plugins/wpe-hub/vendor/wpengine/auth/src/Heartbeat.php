<?php
/**
 * Authenticated site heartbeat and ability synchronization.
 *
 * @package WPE\AI\Auth
 */

declare( strict_types = 1 );

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Refreshes site metadata through the site's existing OAuth credentials.
 *
 * @since 1.8.0
 */
class Heartbeat {

	/**
	 * Minimum interval between automatic attempts.
	 */
	const INTERVAL = HOUR_IN_SECONDS;

	/**
	 * Minimum interval before retrying after a failed attempt.
	 *
	 * A dirty catalog is allowed to beat ahead of INTERVAL so a plugin change
	 * reaches the gateway promptly, but only while the last attempt actually
	 * worked. Once one fails, the dirty flag stays set — it is cleared only on
	 * success — and `admin_init` fires on every wp-admin request including the
	 * `admin-ajax.php` calls WordPress core's own Heartbeat API makes every
	 * 15-60 seconds per open tab. Without a floor here, a single open admin tab
	 * pointed at an unreachable gateway would issue a full-catalog POST every
	 * few seconds forever, and the fleet would amplify a gateway outage into a
	 * retry storm against the service that is already down.
	 */
	const RETRY_INTERVAL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Lock lifetime in seconds.
	 */
	const LOCK_TTL = 60;

	/**
	 * Persistent option names.
	 */
	const OPTION_LAST_ATTEMPT      = 'wpe_auth_heartbeat_last_attempt';
	const OPTION_LAST_SUCCESS      = 'wpe_auth_heartbeat_last_success';
	const OPTION_LOCK              = 'wpe_auth_heartbeat_lock';
	const OPTION_DIRTY             = 'wpe_auth_abilities_dirty';
	const OPTION_HASH              = 'wpe_auth_abilities_hash';
	const OPTION_LAST_SYNC         = 'wpe_auth_abilities_last_sync';
	const OPTION_REVOCATION_REASON = 'wpe_auth_revocation_reason';

	/**
	 * Gateway error that definitively identifies a removed site authorization.
	 */
	const REVOCATION_ERROR = 'site_authorization_revoked';

	/**
	 * HTTP client.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Token provider.
	 *
	 * @var Token
	 */
	private $token;

	/**
	 * Whether a lifecycle event marked the catalog dirty in this request.
	 *
	 * @var bool
	 */
	private $marked_this_request = false;

	/**
	 * Constructor.
	 *
	 * @since 1.8.0
	 *
	 * @param Client $client HTTP client.
	 * @param Token  $token  Access-token provider.
	 */
	public function __construct( Client $client, Token $token ) {
		$this->client = $client;
		$this->token  = $token;
	}

	/**
	 * Register heartbeat and lifecycle hooks.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'admin_init', array( $this, 'maybe_send' ) );
		add_action( 'upgrader_process_complete', array( $this, 'on_upgrader_complete' ), 10, 2 );
		add_action( 'activated_plugin', array( $this, 'mark_abilities_dirty' ) );
		add_action( 'deactivated_plugin', array( $this, 'mark_abilities_dirty' ) );
		add_action( 'deleted_plugin', array( $this, 'mark_abilities_dirty' ) );
		add_action( 'deleted_theme', array( $this, 'mark_abilities_dirty' ) );
		add_action( 'switch_theme', array( $this, 'mark_abilities_dirty' ) );
		add_action( 'update_option_permalink_structure', array( $this, 'mark_abilities_dirty' ) );
		add_action( 'wpe_auth_after_registration', array( $this, 'mark_abilities_dirty' ) );
	}

	/**
	 * Send the hourly heartbeat on an authenticated wp-admin request.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function maybe_send(): void {
		if ( ! is_admin() || ! is_user_logged_in() || ! $this->is_connected() ) {
			return;
		}

		$is_due    = $this->is_due();
		$has_dirty = ! $this->marked_this_request && (bool) get_option( self::OPTION_DIRTY, false );
		if ( ! $is_due && ! $has_dirty ) {
			return;
		}

		if ( ! $this->acquire_lock() ) {
			return;
		}

		try {
			$payload = array();
			$this->add_changed_abilities( $payload );
			if ( ! $is_due && ! isset( $payload['abilities'] ) ) {
				return;
			}

			// The retry floor is deliberately applied here rather than at the
			// gate above: an unchanged dirty catalog is resolved entirely
			// locally by add_changed_abilities(), which clears the flag without
			// touching the network, and throttling that would leave the flag
			// set for no benefit. Only a dirty-triggered send needs the floor;
			// an interval-driven one is already throttled by INTERVAL.
			if ( ! $is_due && ! $this->retry_allowed() ) {
				return;
			}

			update_option( self::OPTION_LAST_ATTEMPT, time(), false );
			$result = $this->send( $payload );

			if ( ! is_wp_error( $result ) ) {
				update_option( self::OPTION_LAST_SUCCESS, time(), false );
				$this->persist_ability_success( $payload, $result );
			}
		} finally {
			delete_option( self::OPTION_LOCK );
		}
	}

	/**
	 * Send current metadata with optional abilities and plugin status.
	 *
	 * @since 1.8.0
	 *
	 * @param array<string, mixed> $payload Optional fields: site_info, abilities, plugin_status.
	 * @return array<string, mixed>|WP_Error Validated response, or WP_Error.
	 */
	public function send( array $payload = array() ) {
		if ( ! $this->is_connected() ) {
			return new WP_Error(
				'wpe_auth_heartbeat_not_connected',
				__( 'The site must be connected before sending a heartbeat.', 'wpe-auth-core' )
			);
		}

		$access_token = $this->token->get_token();
		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		if ( ! isset( $payload['site_info'] ) ) {
			$payload['site_info'] = SiteInfo::collect();
		}
		$result = $this->client->heartbeat_site(
			Core::gateway_url(),
			$access_token,
			(string) get_option( 'wpe_auth_client_id', '' ),
			$payload
		);
		if ( $this->is_revocation_response( $result ) ) {
			Core::clear_registration();
			update_option(
				self::OPTION_REVOCATION_REASON,
				__( 'Your site authorization was revoked in Power Console. Reconnect this site to continue.', 'wpe-auth-core' ),
				false
			);
		}

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $this->validate_response( $result );
	}

	/**
	 * Whether a gateway error definitively identifies a revoked authorization.
	 *
	 * A bare 404 is intentionally insufficient: only the authenticated
	 * heartbeat's explicit machine-readable error code clears credentials.
	 *
	 * @param array<string, mixed>|WP_Error $result Heartbeat client result.
	 * @return bool True for the explicit revoked response contract.
	 */
	private function is_revocation_response( $result ): bool {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}

		$data = $result->get_error_data();
		return is_array( $data )
			&& 404 === (int) ( $data['status_code'] ?? 0 )
			&& self::REVOCATION_ERROR === (string) ( $data['error'] ?? '' );
	}

	/**
	 * Force a fresh ability catalog push, bypassing hash and hourly throttles.
	 *
	 * @since 1.8.0
	 *
	 * @return array<string, mixed>|WP_Error Heartbeat result, or WP_Error.
	 */
	public function force_ability_sync() {
		$abilities = AbilityCatalog::collect();
		$payload   = array(
			'abilities' => $abilities,
		);
		$result    = $this->send( $payload );

		if ( ! is_wp_error( $result ) ) {
			$this->persist_ability_success( $payload, $result );
		}

		return $result;
	}

	/**
	 * Mark the ability catalog dirty after a discrete WordPress change.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function mark_abilities_dirty(): void {
		$this->marked_this_request = true;
		update_option( self::OPTION_DIRTY, 1, false );
	}

	/**
	 * Make the next wp-admin request send a heartbeat, ignoring the interval.
	 *
	 * For events that change gateway-side site state the site needs reflected
	 * back promptly — completing a Connect WordPress Account handshake, after
	 * which the connection's validation state has moved on and the site would
	 * otherwise keep reporting the pre-handshake picture until the hourly
	 * window reopened. Distinct from mark_abilities_dirty(), which
	 * additionally pushes the whole ability catalog; this only reopens the
	 * interval.
	 *
	 * @since 1.8.0
	 *
	 * @return void
	 */
	public function mark_due(): void {
		delete_option( self::OPTION_LAST_ATTEMPT );
	}

	/**
	 * Mark relevant plugin, theme, or core installer operations dirty.
	 *
	 * @since 1.8.0
	 *
	 * @param \WP_Upgrader         $upgrader   Upgrader instance.
	 * @param array<string, mixed> $hook_extra Upgrader operation details.
	 * @return void
	 */
	public function on_upgrader_complete( $upgrader, array $hook_extra ): void {
		unset( $upgrader );

		$type   = isset( $hook_extra['type'] ) ? (string) $hook_extra['type'] : '';
		$action = isset( $hook_extra['action'] ) ? (string) $hook_extra['action'] : '';
		if ( in_array( $type, array( 'plugin', 'theme', 'core' ), true ) && in_array( $action, array( 'install', 'update' ), true ) ) {
			$this->mark_abilities_dirty();
		}
	}

	/**
	 * Add abilities only when a prior request marked them dirty and the hash changed.
	 *
	 * @param array<string, mixed> $payload Heartbeat payload.
	 * @return void
	 */
	private function add_changed_abilities( array &$payload ): void {
		if ( $this->marked_this_request || ! get_option( self::OPTION_DIRTY, false ) ) {
			return;
		}

		$abilities = AbilityCatalog::collect();
		$hash      = AbilityCatalog::hash( $abilities );
		if ( hash_equals( (string) get_option( self::OPTION_HASH, '' ), $hash ) ) {
			delete_option( self::OPTION_DIRTY );
			return;
		}

		$payload['abilities'] = $abilities;
	}

	/**
	 * Persist a successfully pushed ability catalog.
	 *
	 * @param array<string, mixed> $payload Heartbeat payload.
	 * @param array<string, mixed> $result  Validated heartbeat response.
	 * @return void
	 */
	private function persist_ability_success( array $payload, array $result ): void {
		if ( ! isset( $payload['abilities'] ) || ! is_array( $payload['abilities'] ) ) {
			return;
		}

		update_option( self::OPTION_HASH, AbilityCatalog::hash( $payload['abilities'] ), false );

		// abilities_synced_at is the one optional field in the response. Casting
		// an absent value would persist an empty string that reads as a real
		// timestamp downstream, so leave the previous value in place instead.
		if ( isset( $result['abilities_synced_at'] ) && is_string( $result['abilities_synced_at'] ) ) {
			update_option( self::OPTION_LAST_SYNC, $result['abilities_synced_at'], false );
		}

		delete_option( self::OPTION_DIRTY );
	}

	/**
	 * Whether the automatic heartbeat interval has elapsed.
	 *
	 * @return bool True when due.
	 */
	private function is_due(): bool {
		$last_attempt = (int) get_option( self::OPTION_LAST_ATTEMPT, 0 );
		return 0 === $last_attempt || ( time() - $last_attempt ) >= self::INTERVAL;
	}

	/**
	 * Whether a dirty catalog may beat ahead of the hourly interval.
	 *
	 * True while the gateway is healthy, so a plugin or theme change is
	 * reported immediately. Once an attempt fails, the dirty flag survives and
	 * would otherwise re-fire on every single wp-admin request, so failures
	 * fall back to RETRY_INTERVAL until one succeeds.
	 *
	 * @since 1.8.0
	 *
	 * @return bool True when a dirty-triggered send may proceed now.
	 */
	private function retry_allowed(): bool {
		$last_attempt = (int) get_option( self::OPTION_LAST_ATTEMPT, 0 );
		$last_success = (int) get_option( self::OPTION_LAST_SUCCESS, 0 );

		if ( $last_success >= $last_attempt ) {
			return true;
		}

		return ( time() - $last_attempt ) >= self::RETRY_INTERVAL;
	}

	/**
	 * Acquire an option-backed short lock, replacing an expired lock.
	 *
	 * @return bool True when acquired.
	 */
	private function acquire_lock(): bool {
		$now = time();
		if ( add_option( self::OPTION_LOCK, $now, '', false ) ) {
			return true;
		}

		$locked_at = (int) get_option( self::OPTION_LOCK, 0 );
		if ( $locked_at > 0 && ( $now - $locked_at ) < self::LOCK_TTL ) {
			return false;
		}

		delete_option( self::OPTION_LOCK );
		return add_option( self::OPTION_LOCK, $now, '', false );
	}

	/**
	 * Check local registration state without triggering a network request.
	 *
	 * @return bool True when connected.
	 */
	private function is_connected(): bool {
		return (bool) get_option( 'wpe_auth_registered', false )
			&& '' !== (string) get_option( 'wpe_auth_client_id', '' );
	}

	/**
	 * Validate and normalize the heartbeat response contract.
	 *
	 * @param array<string, mixed> $response Decoded response.
	 * @return array<string, mixed>|WP_Error Normalized response, or WP_Error.
	 */
	private function validate_response( array $response ) {
		$required = array( 'last_site_update_at', 'abilities_count', 'plugin_status' );
		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $response ) ) {
				return new WP_Error(
					'wpe_auth_heartbeat_invalid_response',
					__( 'The heartbeat response was missing a required field.', 'wpe-auth-core' ),
					array( 'field' => $field )
				);
			}
		}

		$abilities_synced_at = isset( $response['abilities_synced_at'] ) ? $response['abilities_synced_at'] : null;
		if ( ! is_string( $response['last_site_update_at'] )
			|| ( null !== $abilities_synced_at && ! is_string( $abilities_synced_at ) )
			|| ! is_numeric( $response['abilities_count'] )
			|| ! is_string( $response['plugin_status'] )
		) {
			return new WP_Error(
				'wpe_auth_heartbeat_invalid_response',
				__( 'The heartbeat response contained invalid field types.', 'wpe-auth-core' )
			);
		}

		return array(
			'last_site_update_at' => $response['last_site_update_at'],
			'abilities_synced_at' => $abilities_synced_at,
			'abilities_count'     => (int) $response['abilities_count'],
			'plugin_status'       => $response['plugin_status'],
		);
	}
}
