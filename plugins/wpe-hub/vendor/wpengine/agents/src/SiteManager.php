<?php
/**
 * Read facade for registered site records on the AI Gateway.
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps {@see RestClient} with the gateway's site lookup, used to resolve a
 * site's `project_id` (required when grounding an agent). Returns the decoded
 * record on success or a {@see WP_Error} on failure.
 *
 * @since 0.2.0
 */
class SiteManager {

	/**
	 * Transport client.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param RestClient|null $client Optional transport client. Defaults to a new instance.
	 */
	public function __construct( ?RestClient $client = null ) {
		$this->client = $client ?? new RestClient();
	}

	/**
	 * Fetch the registered site record from the gateway.
	 *
	 * Resolves the site identifier from options: uses `wpe_auth_site_id` when
	 * stored, falling back to `wpe_auth_client_id` for sites that have not yet
	 * acquired a stable ID. When a site ID is absent locally but the gateway
	 * response includes one, it is persisted for subsequent calls.
	 *
	 * @return array<string, mixed>|WP_Error Decoded site record (incl. `project_id`) on success, WP_Error on failure.
	 */
	public function get() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$site_id    = $this->site_id();
		$client_id  = function_exists( 'wpe_auth_get_client_id' ) ? wpe_auth_get_client_id() : '';
		$identifier = '' !== $site_id ? $site_id : $client_id;

		if ( '' === trim( $identifier ) ) {
			return new WP_Error( 'wpe_agents_not_registered', __( 'The site is not registered with WP Engine.', 'wpe-agents' ) );
		}

		$result = $this->client->get_site( $identifier );

		// Upgrade path: persist the stable site_id returned by the gateway so
		// subsequent calls use it directly instead of falling back to client_id.
		$this->maybe_store_site_id( $result );

		return $result;
	}

	/**
	 * Resolve the stable site ID stored for this site.
	 *
	 * Falls back to the option when the loaded auth library predates the
	 * accessor, so this class never ignores an ID it would itself persist.
	 *
	 * @return string The site ID, or empty string when none is stored.
	 */
	private function site_id(): string {
		if ( function_exists( 'wpe_auth_get_site_id' ) ) {
			return (string) wpe_auth_get_site_id();
		}

		return (string) get_option( 'wpe_auth_site_id', '' );
	}

	/**
	 * Persist the stable site ID from a `/v1/sites` response, when it carries one.
	 *
	 * Re-reads current connection state rather than trusting the value resolved
	 * before the request. A disconnect or reconnect may have landed while this
	 * call was in flight; writing the response's site_id in that window would
	 * resurrect an identifier clear_registration() deleted, or bind the new
	 * credential to the prior tenant's row.
	 *
	 * @param array<string, mixed>|WP_Error $result Decoded site record or error.
	 *
	 * @return void
	 */
	private function maybe_store_site_id( $result ): void {
		if ( ! $this->should_persist_site_id( $result ) ) {
			return;
		}

		update_option( 'wpe_auth_site_id', $result['site_id'], false );
	}

	/**
	 * Whether a `/v1/sites` body may be written to wpe_auth_site_id.
	 *
	 * @param array<string, mixed>|WP_Error $result Decoded site record or error.
	 *
	 * @return bool
	 */
	private function should_persist_site_id( $result ): bool {
		if ( is_wp_error( $result )
			|| ! isset( $result['site_id'] )
			|| ! is_string( $result['site_id'] )
			|| '' === $result['site_id']
		) {
			return false;
		}

		// Pre-filter on the possibly-cached value before paying for the bust below.
		// The steady state is "an ID is already stored", and a stale non-empty read
		// can only skip the write — the safe direction — so sites past the upgrade
		// path never pay for it.
		if ( '' !== $this->site_id() ) {
			return false;
		}

		$this->refresh_connection_options();

		// Read again now the cached copies are gone: a reconnect under the same
		// client_id may have stored an ID while this call was in flight, and that
		// one is newer than the response being handled here.
		if ( '' !== $this->site_id() ) {
			return false;
		}

		if ( function_exists( 'wpe_auth_is_connected' ) && ! wpe_auth_is_connected() ) {
			return false;
		}

		$current_client = function_exists( 'wpe_auth_get_client_id' )
			? (string) wpe_auth_get_client_id()
			: (string) get_option( 'wpe_auth_client_id', '' );
		if ( '' === $current_client ) {
			return false;
		}

		if ( isset( $result['client_id'] )
			&& is_string( $result['client_id'] )
			&& '' !== $result['client_id']
			&& $result['client_id'] !== $current_client
		) {
			return false;
		}

		return true;
	}

	/**
	 * Drop the cached copies of the options the persistence guard reads.
	 *
	 * The guard exists to notice a disconnect that landed while the request was
	 * in flight, but `get_option()` is served from WordPress's per-request cache
	 * and this request already read these options before the round trip — to
	 * build the lookup identifier and sign the call. A `clear_registration()`
	 * running in another PHP process deletes the rows without touching this
	 * process's cached copies, so re-reading them would return pre-disconnect
	 * state and the guard would pass on a site that is no longer connected.
	 *
	 * All three options are stored with `autoload = false`, so each is cached
	 * under its own key in the `options` group: dropping them costs one fresh
	 * read apiece rather than reloading the whole autoloaded set. Reached only on
	 * the upgrade path, where no site_id is stored yet and a write is otherwise
	 * about to happen.
	 *
	 * @return void
	 */
	private function refresh_connection_options(): void {
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			return;
		}

		foreach ( array( 'wpe_auth_site_id', 'wpe_auth_registered', 'wpe_auth_client_id' ) as $option ) {
			wp_cache_delete( $option, 'options' );
		}
	}
}
