<?php
/**
 * Gate for the always-on admin popout launcher.
 *
 * @package Power_Coworker
 */

declare( strict_types=1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Determines whether the floating Coworker popout may load on wp-admin pages.
 *
 * The gate reads one local, client-scoped option holding the canonical agent's
 * id. Agent lifecycle writes it — create, a PATCH that leaves the agent
 * canonical, or a list that returns a canonical row — so the Coworker admin
 * page populates it on first load and nothing probes the gateway during an
 * admin render. A missing id hides the popout. Opening the popout then GETs the
 * remembered agent; a 404 clears the id.
 */
final class PopoutAvailability {

	/**
	 * Option key prefix holding the canonical Coworker agent id.
	 *
	 * Live keys are this prefix plus `_{sha256(client_id)}`, so a site that
	 * reconnects to a different project does not inherit the previous project's
	 * agent id.
	 *
	 * An option rather than a transient: the launcher must stay visible for as
	 * long as the agent exists, and a persistent object cache may evict a
	 * transient at any time regardless of its timeout. Written non-autoloaded —
	 * only admin renders and the popout read it.
	 *
	 * @var string
	 */
	public const AGENT_READY_OPTION = 'power_coworker_popout_agent';

	/**
	 * Whether the popout assets and mount point may be enqueued.
	 *
	 * Requires a fully connected site, completed hub first-run, and a remembered
	 * canonical Coworker agent.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		/**
		 * Short-circuit the popout availability check.
		 *
		 * @param bool|null $enabled Null to use the default gate; bool to override.
		 */
		$override = apply_filters( 'power_coworker_popout_enabled', null );
		if ( null !== $override ) {
			return (bool) $override;
		}

		if ( ! (bool) get_option( 'wpe_auth_registered', false ) ) {
			return false;
		}

		if ( '' === self::current_client_id() ) {
			return false;
		}

		// Resolved as a callable rather than a static call on the class: FirstRun
		// ships in the Power plugin, which this plugin neither depends on nor
		// analyses, so the symbol is only knowable at runtime.
		$resolve_first_run = array( '\WPE\AI\Power\FirstRun', 'resolve_completed' );

		if ( is_callable( $resolve_first_run ) ) {
			// resolve_completed(), not is_completed(): BEES-733 auto-skips
			// onboarding when every first-run tool is already active, and that
			// write used to run only on Power Overview bootstrap. The popout
			// is gated on the same flag on every wp-admin screen, so an
			// upgraded site with tools already on stayed launcher-less until
			// the operator opened Overview once.
			//
			// Probed for the method, not just the class: Coworker and Power
			// update independently, and resolve_completed() landed in Power
			// 0.15.0. An older Power still ships FirstRun without it, where a
			// static call would fatal on every admin screen this gate runs on.
			// Fall through to the option that flow already wrote — FirstRun's
			// OPTION is 'power_first_run_completed', so the branch below reads
			// the same state is_completed() would.
			if ( ! (bool) call_user_func( $resolve_first_run ) ) {
				return false;
			}
		} elseif ( ! (bool) get_option( 'power_first_run_completed', false ) ) {
			return false;
		}

		return '' !== self::remembered_agent_id();
	}

	/**
	 * Persist that this client owns a canonical Coworker agent.
	 *
	 * @param string $agent_id Gateway agent id.
	 *
	 * @return void
	 */
	public static function remember( string $agent_id ): void {
		if ( '' === $agent_id ) {
			return;
		}

		$client_id = self::current_client_id();
		if ( '' === $client_id ) {
			return;
		}

		update_option( self::agent_option_key( $client_id ), $agent_id, false );
	}

	/**
	 * Remembered canonical agent id for the current client, if any.
	 *
	 * Empty when nothing has been remembered or the site is not registered. The
	 * popout uses this to GET the agent on open.
	 *
	 * @return string
	 */
	public static function remembered_agent_id(): string {
		$client_id = self::current_client_id();
		if ( '' === $client_id ) {
			return '';
		}

		$stored = get_option( self::agent_option_key( $client_id ), '' );

		return is_string( $stored ) ? $stored : '';
	}

	/**
	 * Drop the remembered id when a GET for it returns not found.
	 *
	 * @param string $agent_id Agent id that was requested.
	 *
	 * @return void
	 */
	public static function forget_if_remembered( string $agent_id ): void {
		if ( '' === $agent_id || self::remembered_agent_id() !== $agent_id ) {
			return;
		}

		self::bust_agent_cache();
	}

	/**
	 * Forget this client's canonical agent, hiding the popout until the next
	 * lifecycle write remembers one again.
	 *
	 * @return void
	 */
	public static function bust_agent_cache(): void {
		$client_id = self::current_client_id();
		if ( '' === $client_id ) {
			return;
		}

		delete_option( self::agent_option_key( $client_id ) );
	}

	/**
	 * Current WP Engine auth client ID.
	 *
	 * @return string Empty when the site is not registered.
	 */
	private static function current_client_id(): string {
		return function_exists( 'wpe_auth_get_client_id' )
			? (string) wpe_auth_get_client_id()
			: (string) get_option( 'wpe_auth_client_id', '' );
	}

	/**
	 * Option key for the remembered agent id, scoped to one auth client.
	 *
	 * @param string $client_id Auth client ID.
	 *
	 * @return string
	 */
	private static function agent_option_key( string $client_id ): string {
		return self::AGENT_READY_OPTION . '_' . hash( 'sha256', $client_id );
	}
}
