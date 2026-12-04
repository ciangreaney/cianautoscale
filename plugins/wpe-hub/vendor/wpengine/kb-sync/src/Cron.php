<?php
/**
 * Background continuation of an in-progress Knowledge Base sync.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WPE\AI\KnowledgeBase\Sync\Debug;
use WPE\AI\KnowledgeBase\Sync\Plugin as SyncPlugin;
use WPE\AI\KnowledgeBase\Sync\Status;

/**
 * Advances a running sync via WP-Cron, so a full index completes even if no
 * admin keeps the settings page open.
 *
 * Each cron invocation drains as many batches as fit inside a wall-clock budget
 * (well under the ~30s a cron callback may run), rather than one batch per
 * event. A sync too large to finish in one window reschedules itself a few
 * seconds out and continues. The sync engine's own lock keeps cron and
 * request-driven batches from overlapping.
 *
 * @since 0.1.0
 */
class Cron {

	/**
	 * Cron hook that continues an in-progress sync.
	 *
	 * @var string
	 */
	const HOOK = 'wpe_kb_settings_continue_sync';

	/**
	 * Seconds to wait before the next continuation window. Only used when a sync
	 * is too large to finish inside a single {@see Cron::MAX_RUN_SECONDS} pass.
	 *
	 * @var int
	 */
	const INTERVAL = 5;

	/**
	 * Wall-clock budget for a single cron invocation, in seconds. Kept under the
	 * ~30s a cron callback may run: the clock is checked before each batch, and a
	 * batch can itself take a few seconds, so this leaves a little headroom.
	 *
	 * @var int
	 */
	const MAX_RUN_SECONDS = 25;

	/**
	 * Hard cap on batches drained in one invocation, as a backstop against an
	 * unexpectedly cheap-but-endless loop. At 100 documents per batch this is
	 * far more than any single window can realistically process.
	 *
	 * @var int
	 */
	const MAX_BATCHES_PER_RUN = 500;

	/**
	 * True while run()'s drain loop is executing, so the maybe_schedule() hook
	 * bound to each trigger_index does not queue a continuation mid-loop; run()
	 * schedules exactly once after the loop instead.
	 *
	 * @var bool
	 */
	private $in_run_loop = false;

	/**
	 * Register cron hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run' ) );
		// After a request-driven trigger has run its batch (sync handler is
		// priority 10), schedule a cron continuation if the sync is still in
		// progress. Suppressed while run()'s own loop is draining batches.
		add_action( 'wpe/knowledgebase/trigger_index', array( $this, 'maybe_schedule' ), 20 );
	}

	/**
	 * Schedule a continuation event when a sync is in progress.
	 *
	 * @return void
	 */
	public function maybe_schedule(): void {
		// The drain loop schedules once after it finishes; don't queue per batch.
		if ( $this->in_run_loop ) {
			return;
		}

		if ( ! $this->is_in_progress() ) {
			Debug::log( 'cron.maybe_schedule.skip', array( 'reason' => 'not_in_progress' ) );
			return;
		}

		// If KB was disabled mid-sync, on_trigger_index() no longer advances the
		// state (it gates on is_active()), so it would stay in_progress forever.
		// Stop rescheduling so cron doesn't loop indefinitely; re-enabling resumes
		// the sync from where it left off.
		if ( ! SyncPlugin::instance()->is_enabled() ) {
			Debug::log( 'cron.maybe_schedule.skip', array( 'reason' => 'disabled' ) );
			return;
		}

		if ( false === wp_next_scheduled( self::HOOK ) ) {
			Debug::log( 'cron.maybe_schedule.arm', array( 'in' => self::INTERVAL ) );
			wp_schedule_single_event( time() + self::INTERVAL, self::HOOK );
		} else {
			Debug::log( 'cron.maybe_schedule.already_armed' );
		}
	}

	/**
	 * Drain batches for the whole invocation budget, then reschedule if needed.
	 *
	 * Loops the trigger_index batch until the sync finishes, the wall-clock
	 * budget is spent, the batch cap is hit, or a batch makes no forward
	 * progress (e.g. the engine lock was held, or KB was disabled mid-sync).
	 * Only after the loop does it schedule the next window, so a continuation is
	 * never queued while this invocation is still working.
	 *
	 * @return void
	 */
	public function run(): void {
		if ( ! $this->is_in_progress() ) {
			Debug::log( 'cron.run.skip', array( 'reason' => 'not_in_progress' ) );
			return;
		}

		$deadline          = microtime( true ) + self::MAX_RUN_SECONDS;
		$batches           = 0;
		$this->in_run_loop = true;

		Debug::log( 'cron.run.enter' );

		do {
			$before = $this->progress_signature();

			// Continue-only: the cron continuation advances an in-progress sync
			// but must never start a new one, so a window that fires just after a
			// sync finishes cannot restart it.
			do_action( 'wpe/knowledgebase/trigger_index', true, true );
			++$batches;

			if ( ! $this->is_in_progress() ) {
				Debug::log(
					'cron.run.break',
					array(
						'reason'  => 'terminal',
						'batches' => $batches,
					)
				);
				break;
			}

			// No forward progress this iteration — the batch couldn't advance
			// (lock held, KB disabled mid-sync, or otherwise stuck). Stop rather
			// than spin; the next window (scheduled below) will retry.
			if ( $this->progress_signature() === $before ) {
				Debug::log(
					'cron.run.break',
					array(
						'reason'  => 'no_progress',
						'batches' => $batches,
						'sig'     => $before,
					)
				);
				break;
			}
		} while ( $batches < self::MAX_BATCHES_PER_RUN && microtime( true ) < $deadline );

		$this->in_run_loop = false;

		Debug::log( 'cron.run.exit', array( 'batches' => $batches ) );

		// Still work left after the budget — queue the next window.
		$this->maybe_schedule();
	}

	/**
	 * Whether a sync is currently in progress.
	 *
	 * @return bool
	 */
	private function is_in_progress(): bool {
		return Status::STATE_IN_PROGRESS === SyncPlugin::instance()->sync_engine()->status()->state();
	}

	/**
	 * A signature of the sync cursor used to detect forward progress between
	 * batches. Excludes the state's `timestamp`, which is stamped on every save
	 * and would otherwise always look like progress. Also excludes `retries`: a
	 * batch that only failed and bumped the retry counter (e.g. a gateway outage)
	 * has made no real progress, so it must read as "stuck" and break the drain
	 * loop — otherwise the loop would treat each failed retry as progress and hammer
	 * the external API with zero backoff instead of waiting for the next window.
	 *
	 * @return string
	 */
	private function progress_signature(): string {
		$state = SyncPlugin::instance()->sync_state()->get();

		return implode(
			'|',
			array(
				(string) ( $state['status'] ?? '' ),
				(string) ( $state['synced'] ?? 0 ),
				(string) ( $state['type_index'] ?? 0 ),
				(string) ( $state['page'] ?? 0 ),
				(string) ( $state['id_offset'] ?? 0 ),
			)
		);
	}
}
