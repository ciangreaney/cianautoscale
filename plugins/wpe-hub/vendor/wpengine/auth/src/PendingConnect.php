<?php
/**
 * Per-user transient holding the post-DCR, pre-/sites state.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Thin transient wrapper, keyed per WP user. Held outside wp_options so an
 * abandoned connect self-cleans by TTL.
 */
class PendingConnect {

	/**
	 * Transient key prefix; user ID is appended.
	 *
	 * @var string
	 */
	const KEY_PREFIX = 'wpe_auth_pending_connect_';

	/**
	 * Caps an IDLE picker session, NOT total time — every store() call
	 * (including the implicit ones in mint_token_for_pending) resets it.
	 * Activity-extended on purpose: a slow picker shouldn't drop a user
	 * mid-flow into a fresh PKCE+DCR.
	 *
	 * @var int
	 */
	const TTL = 300;

	/**
	 * Persist the pending state for the current user.
	 *
	 * @param array<string, mixed> $payload Pending fields.
	 *
	 * @return void
	 */
	public function store( array $payload ) {
		set_transient( $this->key(), $payload, self::TTL );
	}

	/**
	 * Load the pending state for the current user.
	 *
	 * @return array<string, mixed>|null Decoded payload or null when missing/expired.
	 */
	public function load() {
		$value = get_transient( $this->key() );

		if ( ! is_array( $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Delete the pending state for the current user.
	 *
	 * @return void
	 */
	public function clear() {
		delete_transient( $this->key() );
	}

	/**
	 * Whether a pending state exists for the current user.
	 *
	 * @return bool
	 */
	public function exists(): bool {
		return null !== $this->load();
	}

	/**
	 * Transient key for the current user.
	 *
	 * @return string
	 */
	private function key(): string {
		return self::KEY_PREFIX . get_current_user_id();
	}
}
