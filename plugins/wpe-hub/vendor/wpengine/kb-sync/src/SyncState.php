<?php
/**
 * Persistent, resumable state and lock for the sync engine.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the sync engine's cursor/progress in a non-autoloaded option and a
 * short-lived transient lock that prevents two requests syncing at once.
 *
 * @since 0.1.0
 */
class SyncState {

	/**
	 * Non-autoloaded option holding the sync cursor and progress.
	 *
	 * @var string
	 */
	const OPTION = 'wpe_kb_sync_state';

	/**
	 * Transient key for the rolling sync lock.
	 *
	 * @var string
	 */
	const LOCK = 'wpe_kb_sync_lock';

	/**
	 * Lock lifetime in seconds (one batch should comfortably fit).
	 *
	 * @var int
	 */
	const LOCK_TTL = 60;

	/**
	 * Read the current state, normalised to a complete shape with defaults.
	 *
	 * @return array<string, mixed> Normalised state.
	 */
	public function get(): array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return array_merge( $this->defaults(), $stored );
	}

	/**
	 * Persist the state (non-autoloaded), stamping the change time.
	 *
	 * @param array<string, mixed> $state State to persist.
	 *
	 * @return array<string, mixed> The persisted state, including the stamped timestamp.
	 */
	public function save( array $state ): array {
		$state['timestamp'] = time();
		update_option( self::OPTION, $state, false );

		return $state;
	}

	/**
	 * Reset the state back to idle.
	 *
	 * @return void
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Attempt to acquire the sync lock.
	 *
	 * This is intentionally best-effort: the get/set transient pair is not
	 * atomic, so two concurrent WP-Cron workers can both pass the check and
	 * acquire the lock. The lock only guards against accidental overlap — the
	 * cost of a rare double-acquire is one batch page indexed twice, which is
	 * harmless because document upserts are idempotent (same id, same content).
	 * A self-expiring TTL guarantees the lock is never stuck if a worker dies.
	 *
	 * @return bool True when the lock was acquired, false when already held.
	 */
	public function acquire_lock(): bool {
		if ( false !== get_transient( self::LOCK ) ) {
			return false;
		}

		set_transient( self::LOCK, time(), self::LOCK_TTL );

		return true;
	}

	/**
	 * Release the sync lock.
	 *
	 * @return void
	 */
	public function release_lock(): void {
		delete_transient( self::LOCK );
	}

	/**
	 * Default state shape.
	 *
	 * @return array<string, mixed> Defaults.
	 */
	private function defaults(): array {
		return array(
			'status'     => Status::STATE_IDLE,
			'mode'       => '',
			'post_types' => array(),
			'type_index' => 0,
			'page'       => 1,
			'ids'        => array(),
			'id_offset'  => 0,
			'total'      => 0,
			'synced'     => 0,
			'failed'     => array(),
			'retries'    => 0,
			'message'    => '',
			'timestamp'  => 0,
		);
	}
}
