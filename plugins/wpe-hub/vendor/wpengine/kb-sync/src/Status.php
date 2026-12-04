<?php
/**
 * Knowledge Base sync status value object.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable snapshot of the sync engine's progress.
 *
 * This is the single shape returned by the `wpe/knowledgebase/index_status`
 * filter and the `wpe/knowledgebase/trigger_index` action, and consumed by the
 * settings REST status endpoint.
 *
 * @since 0.1.0
 */
class Status {

	/**
	 * No sync has run, or the index is empty.
	 *
	 * @var string
	 */
	const STATE_IDLE = 'idle';

	/**
	 * A sync is currently running.
	 *
	 * @var string
	 */
	const STATE_IN_PROGRESS = 'in_progress';

	/**
	 * The most recent sync completed successfully.
	 *
	 * @var string
	 */
	const STATE_FINISHED = 'finished';

	/**
	 * The most recent sync ended in an error.
	 *
	 * @var string
	 */
	const STATE_ERROR = 'error';

	/**
	 * Largest progress percentage.
	 *
	 * @var int
	 */
	const PROGRESS_COMPLETE = 100;

	/**
	 * One of the STATE_* constants.
	 *
	 * @var string
	 */
	private $state;

	/**
	 * Number of items indexed so far in the current/last run.
	 *
	 * @var int
	 */
	private $items_indexed;

	/**
	 * Total number of items the current/last run will process.
	 *
	 * @var int
	 */
	private $total;

	/**
	 * Unix timestamp (GMT) of the last state change.
	 *
	 * @var int
	 */
	private $timestamp;

	/**
	 * Optional human-readable, already-translated status message.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * Constructor.
	 *
	 * @param string $state         One of the STATE_* constants.
	 * @param int    $items_indexed Items indexed so far.
	 * @param int    $total         Total items to process.
	 * @param int    $timestamp     Unix timestamp (GMT) of the snapshot.
	 * @param string $message       Optional translated status message.
	 */
	public function __construct( string $state, int $items_indexed, int $total, int $timestamp, string $message = '' ) {
		$this->state         = $state;
		$this->items_indexed = max( 0, $items_indexed );
		$this->total         = max( 0, $total );
		$this->timestamp     = $timestamp;
		$this->message       = $message;
	}

	/**
	 * The idle (never-run) status.
	 *
	 * @return self
	 */
	public static function idle(): self {
		return new self( self::STATE_IDLE, 0, 0, 0, '' );
	}

	/**
	 * Current state.
	 *
	 * @return string
	 */
	public function state(): string {
		return $this->state;
	}

	/**
	 * Items indexed so far.
	 *
	 * @return int
	 */
	public function items_indexed(): int {
		return $this->items_indexed;
	}

	/**
	 * Total items to process.
	 *
	 * @return int
	 */
	public function total(): int {
		return $this->total;
	}

	/**
	 * Timestamp of the snapshot.
	 *
	 * @return int
	 */
	public function timestamp(): int {
		return $this->timestamp;
	}

	/**
	 * Translated status message.
	 *
	 * @return string
	 */
	public function message(): string {
		return $this->message;
	}

	/**
	 * Progress as a whole percentage between 0 and 100.
	 *
	 * @return int
	 */
	public function progress(): int {
		if ( self::STATE_FINISHED === $this->state ) {
			return self::PROGRESS_COMPLETE;
		}

		if ( $this->total <= 0 ) {
			return 0;
		}

		$percent = (int) floor( ( $this->items_indexed / $this->total ) * self::PROGRESS_COMPLETE );

		return min( self::PROGRESS_COMPLETE, max( 0, $percent ) );
	}

	/**
	 * Serialise for storage or REST output.
	 *
	 * @return array<string, int|string> Serialised status.
	 */
	public function to_array(): array {
		return array(
			'status'        => $this->state,
			'progress'      => $this->progress(),
			'items_indexed' => $this->items_indexed,
			'total'         => $this->total,
			'timestamp'     => $this->timestamp,
			'message'       => $this->message,
		);
	}

	/**
	 * Rehydrate from a stored array.
	 *
	 * @param array<string, mixed> $data Serialised status (as produced by to_array()).
	 *
	 * @return self
	 */
	public static function from_array( array $data ): self {
		return new self(
			isset( $data['status'] ) ? (string) $data['status'] : self::STATE_IDLE,
			isset( $data['items_indexed'] ) ? (int) $data['items_indexed'] : 0,
			isset( $data['total'] ) ? (int) $data['total'] : 0,
			isset( $data['timestamp'] ) ? (int) $data['timestamp'] : 0,
			isset( $data['message'] ) ? (string) $data['message'] : ''
		);
	}
}
