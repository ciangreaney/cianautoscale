<?php
/**
 * Daily collection metadata reconciliation.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules a jittered daily repair pass for collection metadata.
 *
 * The one-shot upgrade path remains the fast migration mechanism. This cron is
 * a fallback for sites where that path never executes and for later metadata
 * drift. It is armed only after a collection has been bound.
 *
 * @since 0.2.0
 */
class CollectionReconcileCron {

	/**
	 * Scheduled event hook.
	 *
	 * @var string
	 */
	const HOOK = 'wpe_kb_sync_reconcile_collection';

	/**
	 * Register scheduling and execution hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_schedule' ) );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Schedule the first daily run at a random point in the next 24 hours.
	 *
	 * Jitter prevents all sites upgraded in the same release window from
	 * reconciling against the gateway at once.
	 *
	 * @return void
	 */
	public function maybe_schedule(): void {
		if ( '' === Plugin::instance()->collections()->collection_id() ) {
			return;
		}

		if ( false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}

		wp_schedule_event(
			time() + wp_rand( 1, DAY_IN_SECONDS ),
			'daily',
			self::HOOK
		);
	}

	/**
	 * Run the public reconciliation action.
	 *
	 * Connection and binding checks remain centralized in {@see Hooks}.
	 *
	 * @return void
	 */
	public function run(): void {
		do_action( 'wpe/knowledgebase/reconcile_collection' );
	}
}
