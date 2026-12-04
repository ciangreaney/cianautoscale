<?php
/**
 * Registers the public KB Sync hook contract and auto-index bindings.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Post;

/**
 * Binds WordPress hooks to the sync engine.
 *
 * Public contract (consumed by other wordpress/services):
 * - action `wpe/knowledgebase/trigger_index`         — start/continue a sync.
 * - action `wpe/knowledgebase/empty`                 — clear the index (post types or 'all').
 * - action `wpe/knowledgebase/reconcile_collection` — backfill collection metadata.
 * - filter `wpe/knowledgebase/index_status`        — read the current {@see Status} as an array.
 *
 * Automatic indexing on publish/update/delete only runs when KB is both
 * enabled (the settings toggle) and the site is connected.
 *
 * @since 0.1.0
 */
class Hooks {

	/**
	 * Non-autoloaded option holding the enabled toggle.
	 *
	 * @var string
	 */
	const OPTION_ENABLED = 'wpe_kb_sync_enabled';

	/**
	 * Sync engine.
	 *
	 * @var SyncEngine
	 */
	private $engine;

	/**
	 * Post enumerator.
	 *
	 * @var PostQuery
	 */
	private $query;

	/**
	 * Collection manager.
	 *
	 * @var CollectionManager
	 */
	private $collections;

	/**
	 * Constructor.
	 *
	 * @param SyncEngine        $engine      Sync engine.
	 * @param PostQuery         $query       Post enumerator.
	 * @param CollectionManager $collections Collection manager.
	 */
	public function __construct( SyncEngine $engine, PostQuery $query, CollectionManager $collections ) {
		$this->engine      = $engine;
		$this->query       = $query;
		$this->collections = $collections;
	}

	/**
	 * Register all hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wpe/knowledgebase/trigger_index', array( $this, 'on_trigger_index' ), 10, 2 );
		add_action( 'wpe/knowledgebase/empty', array( $this, 'on_empty' ), 10, 1 );
		add_action( 'wpe/knowledgebase/reconcile_collection', array( $this, 'on_reconcile_collection' ), 10, 0 );
		add_filter( 'wpe/knowledgebase/index_status', array( $this, 'on_index_status' ), 10, 1 );

		add_action( 'wp_after_insert_post', array( $this, 'on_save_post' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'on_remove_post' ), 10, 1 );
		add_action( 'wp_trash_post', array( $this, 'on_remove_post' ), 10, 1 );
	}

	/**
	 * Handle the trigger_index action.
	 *
	 * @param mixed $target        Post types, post IDs, or true. Defaults to true.
	 * @param bool  $continue_only When true, only advance a sync already in
	 *                             progress; never start a new one. The cron
	 *                             continuation and the browser poll pass this so
	 *                             they cannot restart a just-finished sync.
	 *
	 * @return void
	 */
	public function on_trigger_index( $target = true, bool $continue_only = false ): void {
		// Require both the enabled toggle and a connection: indexing must never
		// proceed while the feature is off, regardless of which caller fired the
		// action (REST sync, cron continuation, or a settings change). Mirrors the
		// on_save_post guard, so disabling KB also halts an in-progress sync.
		$enabled   = $this->is_enabled();
		$connected = $this->is_connected();

		if ( ! $enabled || ! $connected ) {
			Debug::log(
				'hook.trigger_index.inactive',
				array(
					'enabled'   => $enabled,
					'connected' => $connected,
				)
			);
			return;
		}

		Debug::log( 'hook.trigger_index.active', array( 'continue_only' => $continue_only ) );

		$this->engine->trigger( $target, $continue_only );
	}

	/**
	 * Handle the empty action.
	 *
	 * @param mixed $target Post types, or 'all'/true. Defaults to 'all'.
	 *
	 * @return void
	 */
	public function on_empty( $target = 'all' ): void {
		if ( ! $this->is_connected() ) {
			return;
		}

		$this->engine->empty_index( $target );
	}

	/**
	 * Handle the reconcile_collection action.
	 *
	 * Backfills the bound collection's structured metadata when it differs from
	 * the locally-built payload. Runs when connected and a collection is bound,
	 * regardless of whether indexing is enabled.
	 *
	 * @return void
	 */
	public function on_reconcile_collection(): void {
		if ( ! $this->is_connected() ) {
			return;
		}

		if ( '' === $this->collections->collection_id() ) {
			return;
		}

		$this->collections->reconcile_metadata();
	}

	/**
	 * Provide the current status array to the index_status filter.
	 *
	 * @param mixed $value Incoming filter value (ignored).
	 *
	 * @return array<string, int|string> Status array.
	 */
	public function on_index_status( $value = null ): array {
		unset( $value );

		return $this->engine->status()->to_array();
	}

	/**
	 * Auto-index a post on insert/update.
	 *
	 * @param int     $post_id The post ID.
	 * @param WP_Post $post    The post object.
	 *
	 * @return void
	 */
	public function on_save_post( int $post_id, WP_Post $post ): void {
		if ( ! $this->is_active() || $this->is_ignored_save( $post_id ) ) {
			return;
		}

		if ( ! in_array( $post->post_type, $this->query->indexable_post_types(), true ) ) {
			return;
		}

		$this->engine->index_post( $post_id );
	}

	/**
	 * Auto-remove a post's document on trash/delete.
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return void
	 */
	public function on_remove_post( int $post_id ): void {
		if ( ! $this->is_active() ) {
			return;
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof WP_Post ) {
			return;
		}

		// Only issue a gateway delete for post types we actually index — mirrors
		// on_save_post(), so trashing a revision/attachment/menu-item or a
		// de-selected type never makes a wasted authenticated request.
		if ( ! in_array( $post->post_type, $this->query->indexable_post_types(), true ) ) {
			return;
		}

		$this->engine->delete_post_document( $post );
	}

	/**
	 * Whether a save should be ignored (revisions, autosaves, bulk autosave).
	 *
	 * @param int $post_id The post ID.
	 *
	 * @return bool
	 */
	private function is_ignored_save( int $post_id ): bool {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return true;
		}

		return wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id );
	}

	/**
	 * Whether automatic indexing is active (enabled and connected).
	 *
	 * @return bool
	 */
	private function is_active(): bool {
		return $this->is_enabled() && $this->is_connected();
	}

	/**
	 * Whether the KB indexing toggle is on.
	 *
	 * @return bool
	 */
	private function is_enabled(): bool {
		return (bool) get_option( self::OPTION_ENABLED, false );
	}

	/**
	 * Whether the site is connected to WP Engine services.
	 *
	 * @return bool
	 */
	private function is_connected(): bool {
		return function_exists( 'wpe_auth_is_connected' ) && wpe_auth_is_connected();
	}
}
