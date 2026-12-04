<?php
/**
 * Batched, resumable, idempotent Knowledge Base sync engine.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Error;
use WP_Post;

/**
 * Drives full (batched) and incremental indexing against the KB REST API.
 *
 * A full sync advances one batch per {@see SyncEngine::trigger()} call and
 * persists its cursor, so large sites are crawled across sequential calls
 * without ever exceeding a request budget or fataling the site.
 *
 * @since 0.1.0
 */
class SyncEngine {

	/**
	 * Page size for enumeration and the synchronous delete pass. The bulk index
	 * endpoint hard-caps a request at 100 documents, so this is also the ceiling
	 * for {@see SyncEngine::INDEX_BATCH_SIZE}.
	 *
	 * @var int
	 */
	const BATCH_SIZE = 100;

	/**
	 * Documents indexed (built, embedded, and bulk-upserted) per batch. Smaller
	 * than the bulk cap so the persisted cursor — and therefore the progress the
	 * UI polls — advances more often during a full crawl. Must be <= BATCH_SIZE.
	 *
	 * @var int
	 */
	const INDEX_BATCH_SIZE = 30;

	/**
	 * Caller-driven retry attempts for a failing batch before it is skipped.
	 *
	 * @var int
	 */
	const MAX_RETRIES = 3;

	/**
	 * Upper bound on pages of documents deleted in a single synchronous
	 * empty_post_types() pass (MAX_EMPTY_PAGES * BATCH_SIZE documents). Caps the
	 * work done inside the admin save request so removing a post type from a very
	 * large site cannot time out; any remainder is left indexed and logged.
	 *
	 * @var int
	 */
	const MAX_EMPTY_PAGES = 100;

	/**
	 * REST client.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Collection identity manager.
	 *
	 * @var CollectionManager
	 */
	private $collections;

	/**
	 * Document builder.
	 *
	 * @var DocumentBuilder
	 */
	private $builder;

	/**
	 * Post enumerator.
	 *
	 * @var PostQuery
	 */
	private $query;

	/**
	 * State + lock store.
	 *
	 * @var SyncState
	 */
	private $state;

	/**
	 * Trigger-target parser.
	 *
	 * @var TargetParser
	 */
	private $target_parser;

	/**
	 * Constructor.
	 *
	 * @param RestClient        $client      REST client.
	 * @param CollectionManager $collections Collection identity manager.
	 * @param DocumentBuilder   $builder     Document builder.
	 * @param PostQuery         $query       Post enumerator.
	 * @param SyncState         $state       State + lock store.
	 */
	public function __construct(
		RestClient $client,
		CollectionManager $collections,
		DocumentBuilder $builder,
		PostQuery $query,
		SyncState $state
	) {
		$this->client        = $client;
		$this->collections   = $collections;
		$this->builder       = $builder;
		$this->query         = $query;
		$this->state         = $state;
		$this->target_parser = new TargetParser( $query );
	}

	/**
	 * Start or continue a full sync, advancing one batch, and return the status.
	 *
	 * @param mixed $target        `true` for everything, an array of post-type
	 *                             slugs, or an array of post IDs. Empty input is a no-op.
	 * @param bool  $continue_only When true, only advance a sync that is already
	 *                             in progress; a terminal/idle state is left
	 *                             untouched instead of starting a new sync. The
	 *                             cron continuation and the browser poll pass this
	 *                             so a call that races a just-finished sync cannot
	 *                             silently restart it (the endless re-sync bug).
	 *
	 * @return Status The post-batch status.
	 */
	public function trigger( $target, bool $continue_only = false ): Status {
		$current = $this->state->get();

		Debug::log(
			'engine.trigger',
			array(
				'state'         => (string) $current['status'],
				'synced'        => (int) $current['synced'],
				'total'         => (int) $current['total'],
				'continue_only' => $continue_only,
			)
		);

		if ( Status::STATE_IN_PROGRESS === $current['status'] ) {
			return $this->process_batch();
		}

		// A continuation (cron/poll) must never begin a new sync — only an
		// explicit start (enable toggle, "Sync now") may. Without this, a poll or
		// cron tick that lands just after a sync finishes would be treated as
		// "start a new sync", resetting progress to zero and looping forever.
		if ( $continue_only ) {
			return $this->status();
		}

		$begun = $this->begin( $target );

		if ( is_wp_error( $begun ) ) {
			return $this->fail( $begun->get_error_message() );
		}

		if ( ! $begun ) {
			return $this->status();
		}

		return $this->process_batch();
	}

	/**
	 * Index (upsert) a single post immediately.
	 *
	 * When the post is no longer eligible, its document is removed instead.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return bool|WP_Error True on success, false when skipped, WP_Error on failure.
	 */
	public function index_post( int $post_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return false;
		}

		if ( ! $this->query->should_index( $post_id, $post ) ) {
			return $this->delete_post_document( $post );
		}

		$collection = $this->resolve_collection();

		if ( is_wp_error( $collection ) ) {
			return $collection;
		}

		$response = $this->client->index_document( $collection, $this->builder->build( $post ) );

		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Remove a single post's document from the index.
	 *
	 * @param WP_Post $post The post object.
	 *
	 * @return bool|WP_Error True on success, false when nothing is indexed, WP_Error on failure.
	 */
	public function delete_post_document( WP_Post $post ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection = $this->collections->collection_id();

		if ( '' === $collection ) {
			return false;
		}

		$response = $this->client->delete_document( $collection, DocumentBuilder::document_id( $post ) );

		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Empty the index for the given target.
	 *
	 * @param mixed $target `true`/`'all'` to clear everything (deletes the
	 *                      collection), or an array of post-type slugs to remove.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function empty_index( $target ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		if ( true === $target || 'all' === $target ) {
			return $this->empty_all();
		}

		if ( ! is_array( $target ) || empty( $target ) ) {
			return true;
		}

		$types = $this->target_parser->sanitize_types( $target );

		return empty( $types ) ? true : $this->empty_post_types( $types );
	}

	/**
	 * The current sync status.
	 *
	 * @return Status
	 */
	public function status(): Status {
		return $this->status_from_state( $this->state->get() );
	}

	/**
	 * Initialise fresh sync state for a target.
	 *
	 * @param mixed $target The trigger target.
	 *
	 * @return bool|WP_Error True when started, false on no-op, WP_Error on failure.
	 */
	private function begin( $target ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$plan = $this->target_parser->normalize( $target );

		if ( null === $plan ) {
			return false;
		}

		$collection = $this->collections->ensure();

		if ( is_wp_error( $collection ) ) {
			return $collection;
		}

		$total = 'ids' === $plan['mode'] ? count( $plan['ids'] ) : $this->query->count( $plan['post_types'] );

		Debug::log(
			'engine.begin',
			array(
				'mode'       => (string) $plan['mode'],
				'total'      => (int) $total,
				'collection' => (string) $collection,
				'types'      => $plan['post_types'],
			)
		);

		$this->state->save(
			array(
				'status'     => Status::STATE_IN_PROGRESS,
				'mode'       => $plan['mode'],
				'post_types' => $plan['post_types'],
				'ids'        => $plan['ids'],
				'type_index' => 0,
				'page'       => 1,
				'page_size'  => self::INDEX_BATCH_SIZE,
				'id_offset'  => 0,
				'total'      => $total,
				'synced'     => 0,
				'failed'     => array(),
				'retries'    => 0,
				'message'    => '',
			)
		);

		return true;
	}

	/**
	 * Process exactly one batch under the sync lock.
	 *
	 * @return Status The post-batch status.
	 */
	private function process_batch(): Status {
		if ( ! $this->state->acquire_lock() ) {
			Debug::log( 'engine.batch.lock_busy' );
			return $this->status();
		}

		$state      = $this->state->get();
		$collection = $this->collections->collection_id();

		Debug::log(
			'engine.batch.enter',
			array(
				'collection' => (string) $collection,
				'synced'     => (int) $state['synced'],
				'total'      => (int) $state['total'],
				'page'       => (int) ( $state['page'] ?? 0 ),
				'type_index' => (int) ( $state['type_index'] ?? 0 ),
			)
		);

		if ( '' === $collection ) {
			// Persist the error state while still holding the lock, then release —
			// otherwise a concurrent worker could acquire the lock and overwrite
			// the state in the gap between release and fail().
			$status = $this->fail( __( 'No Knowledge Base collection is configured.', 'wpe-kb-sync' ) );
			$this->state->release_lock();
			return $status;
		}

		// A change to INDEX_BATCH_SIZE invalidates a persisted `page` cursor from a
		// sync that was already in flight: `paged=N` now points at a different
		// slice, silently skipping or reprocessing posts. When the recorded page
		// size no longer matches, restart the current type's pagination (page 1)
		// — `id_offset` is an absolute offset, so it stays valid across sizes.
		if ( self::INDEX_BATCH_SIZE !== (int) ( $state['page_size'] ?? 0 ) ) {
			$state['page']      = 1;
			$state['page_size'] = self::INDEX_BATCH_SIZE;
		}

		$next = 'ids' === $state['mode']
			? $this->batch_ids( $state, $collection )
			: $this->batch_types( $state, $collection );

		$next = $this->state->save( $next );
		$this->state->release_lock();

		Debug::log(
			'engine.batch.done',
			array(
				'status' => (string) $next['status'],
				'synced' => (int) $next['synced'],
				'total'  => (int) $next['total'],
			)
		);

		return $this->status_from_state( $next );
	}

	/**
	 * Process one batch in post-type crawl mode.
	 *
	 * @param array<string, mixed> $state      Current state.
	 * @param string               $collection Collection ID.
	 *
	 * @return array<string, mixed> Next state.
	 */
	private function batch_types( array $state, string $collection ): array {
		$types = $state['post_types'];

		if ( $state['type_index'] >= count( $types ) ) {
			return $this->finish( $state );
		}

		$ids = $this->query->get_ids( array( $types[ $state['type_index'] ] ), $state['page'], self::INDEX_BATCH_SIZE );

		if ( empty( $ids ) ) {
			++$state['type_index'];
			$state['page'] = 1;

			return $state['type_index'] >= count( $types ) ? $this->finish( $state ) : $state;
		}

		$indexed = $this->index_ids( $ids, $collection );

		if ( is_wp_error( $indexed ) ) {
			return $this->handle_batch_error( $state, $ids, $indexed );
		}

		$state['synced'] += $indexed;
		$state['retries'] = 0;

		// A short page means this was the last page of the type, so advance to the
		// next type now instead of spending another batch fetching an empty page
		// just to discover the type is exhausted.
		if ( count( $ids ) < self::INDEX_BATCH_SIZE ) {
			++$state['type_index'];
			$state['page'] = 1;

			return $state['type_index'] >= count( $types ) ? $this->finish( $state ) : $state;
		}

		++$state['page'];

		return $state;
	}

	/**
	 * Process one batch in explicit-ID mode.
	 *
	 * @param array<string, mixed> $state      Current state.
	 * @param string               $collection Collection ID.
	 *
	 * @return array<string, mixed> Next state.
	 */
	private function batch_ids( array $state, string $collection ): array {
		$slice = array_slice( $state['ids'], $state['id_offset'], self::INDEX_BATCH_SIZE );

		if ( empty( $slice ) ) {
			return $this->finish( $state );
		}

		$indexed = $this->index_ids( $slice, $collection );

		if ( is_wp_error( $indexed ) ) {
			return $this->handle_batch_error( $state, $slice, $indexed );
		}

		$state['id_offset'] += count( $slice );
		$state['synced']    += $indexed;
		$state['retries']    = 0;

		return $state['id_offset'] >= count( $state['ids'] ) ? $this->finish( $state ) : $state;
	}

	/**
	 * Build and bulk-index documents for a set of post IDs.
	 *
	 * @param int[]  $ids        Post IDs.
	 * @param string $collection Collection ID.
	 *
	 * @return int|WP_Error Number of documents indexed, or WP_Error on failure.
	 */
	private function index_ids( array $ids, string $collection ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express int|WP_Error as a native union return type.
		$documents = $this->build_documents( $ids );

		if ( empty( $documents ) ) {
			return 0;
		}

		$response = $this->client->bulk_index_documents( $collection, $documents );

		return is_wp_error( $response ) ? $response : count( $documents );
	}

	/**
	 * Build documents for the eligible posts among the given IDs.
	 *
	 * @param int[] $ids Post IDs.
	 *
	 * @return array<int, array<string, mixed>> Documents.
	 */
	private function build_documents( array $ids ): array {
		// Prime post, term, and meta caches for the whole batch in a few queries
		// so the per-post get_post()/get_the_terms()/get_fields() calls below hit
		// the cache instead of issuing an individual query each (PHP-49).
		_prime_post_caches( array_map( 'intval', $ids ), true, true );

		$documents = array();

		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );

			if ( $post instanceof WP_Post && $this->query->should_index( (int) $id, $post ) ) {
				$documents[] = $this->builder->build( $post );
			}
		}

		return $documents;
	}

	/**
	 * Apply caller-driven retry/skip logic after a failed batch.
	 *
	 * @param array<string, mixed> $state Current state.
	 * @param int[]                $ids   The IDs in the failed batch.
	 * @param WP_Error             $error The batch error.
	 *
	 * @return array<string, mixed> Next state.
	 */
	private function handle_batch_error( array $state, array $ids, WP_Error $error ): array {
		$state['message'] = $error->get_error_message();
		++$state['retries'];

		if ( $state['retries'] <= self::MAX_RETRIES ) {
			return $state;
		}

		$state['failed']  = array_values( array_unique( array_merge( $state['failed'], array_map( 'intval', $ids ) ) ) );
		$state['retries'] = 0;

		if ( 'ids' === $state['mode'] ) {
			$state['id_offset'] += count( $ids );

			return $state['id_offset'] >= count( $state['ids'] ) ? $this->finish( $state ) : $state;
		}

		++$state['page'];

		return $state;
	}

	/**
	 * Mark the sync finished.
	 *
	 * @param array<string, mixed> $state Current state.
	 *
	 * @return array<string, mixed> Finished state.
	 */
	private function finish( array $state ): array {
		$state['status'] = Status::STATE_FINISHED;

		Debug::log(
			'engine.finish',
			array(
				'synced' => (int) $state['synced'],
				'total'  => (int) $state['total'],
			)
		);

		return $state;
	}

	/**
	 * Persist an error status and return it.
	 *
	 * @param string $message Translated error message.
	 *
	 * @return Status
	 */
	private function fail( string $message ): Status {
		$state            = $this->state->get();
		$state['status']  = Status::STATE_ERROR;
		$state['message'] = $message;
		$state            = $this->state->save( $state );

		Debug::log( 'engine.fail', array( 'message' => $message ) );

		return $this->status_from_state( $state );
	}

	/**
	 * Delete the collection and forget all local state.
	 *
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	private function empty_all() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection = $this->collections->collection_id();

		if ( '' !== $collection ) {
			$response = $this->client->delete_collection( $collection );

			if ( is_wp_error( $response ) ) {
				return $response;
			}
		}

		$this->collections->clear();
		$this->state->clear();

		return true;
	}

	/**
	 * Best-effort removal of all documents for the given post types.
	 *
	 * @param string[] $types Post-type slugs.
	 *
	 * @return bool Always true (deletions are best-effort).
	 */
	private function empty_post_types( array $types ): bool {
		$collection = $this->collections->collection_id();

		if ( '' === $collection ) {
			return true;
		}

		$page = 1;
		$ids  = $this->query->get_ids( $types, $page, self::BATCH_SIZE );

		// Bound the synchronous work: this runs in the admin save request, so a
		// site with very many posts of a removed type must not delete one-by-one
		// until the request times out. Stop after MAX_EMPTY_PAGES and log any
		// remainder rather than silently leaving it undeleted.
		while ( ! empty( $ids ) && $page <= self::MAX_EMPTY_PAGES ) {
			$this->delete_documents( $ids, $collection );
			++$page;
			$ids = $this->query->get_ids( $types, $page, self::BATCH_SIZE );
		}

		if ( ! empty( $ids ) ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Surface an incomplete best-effort cleanup so it is not silent; slugs only, no PII.
			error_log( sprintf( 'wpe-kb-sync: document cleanup hit the %d-page cap for post type(s) "%s"; remaining documents were left indexed.', self::MAX_EMPTY_PAGES, implode( ', ', $types ) ) );
		}

		return true;
	}

	/**
	 * Delete documents for the given post IDs (errors ignored, best-effort).
	 *
	 * @param int[]  $ids        Post IDs.
	 * @param string $collection Collection ID.
	 *
	 * @return void
	 */
	private function delete_documents( array $ids, string $collection ): void {
		// Prime post objects for the batch so the per-ID get_post() below (needed
		// only to read the post type for the document ID) hits the cache (PHP-49).
		_prime_post_caches( array_map( 'intval', $ids ), false, false );

		foreach ( $ids as $id ) {
			$post = get_post( (int) $id );

			if ( $post instanceof WP_Post ) {
				$this->client->delete_document( $collection, DocumentBuilder::document_id( $post ) );
			}
		}
	}

	/**
	 * Resolve the collection ID for an incremental write, creating if needed.
	 *
	 * @return string|WP_Error Collection ID, or WP_Error on failure.
	 */
	private function resolve_collection() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$collection = $this->collections->collection_id();

		return '' !== $collection ? $collection : $this->collections->ensure();
	}

	/**
	 * Build a Status object from a state array.
	 *
	 * @param array<string, mixed> $state State.
	 *
	 * @return Status
	 */
	private function status_from_state( array $state ): Status {
		return new Status(
			(string) $state['status'],
			(int) $state['synced'],
			(int) $state['total'],
			(int) $state['timestamp'],
			(string) $state['message']
		);
	}
}
