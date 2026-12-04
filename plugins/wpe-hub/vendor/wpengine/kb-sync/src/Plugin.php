<?php
/**
 * KB Sync orchestrator.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Singleton that wires the KB Sync components together and registers the
 * public hook contract exactly once.
 *
 * Consumers reach the engine and collection manager via the accessors so the
 * settings library (and other plugins) can trigger syncs, read status, and
 * manage the collection without rebuilding the dependency graph.
 *
 * @since 0.1.0
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether hooks have been registered.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * REST client.
	 *
	 * @var RestClient|null
	 */
	private $rest_client = null;

	/**
	 * Collection manager.
	 *
	 * @var CollectionManager|null
	 */
	private $collections = null;

	/**
	 * Document builder.
	 *
	 * @var DocumentBuilder|null
	 */
	private $document_builder = null;

	/**
	 * Collection description builder.
	 *
	 * @var CollectionDescription|null
	 */
	private $collection_description = null;

	/**
	 * Structured collection metadata builder.
	 *
	 * @var CollectionMetadata|null
	 */
	private $collection_metadata = null;

	/**
	 * Post enumerator.
	 *
	 * @var PostQuery|null
	 */
	private $post_query = null;

	/**
	 * Sync state store.
	 *
	 * @var SyncState|null
	 */
	private $sync_state = null;

	/**
	 * Sync engine.
	 *
	 * @var SyncEngine|null
	 */
	private $sync_engine = null;

	/**
	 * Hook registrar.
	 *
	 * @var Hooks|null
	 */
	private $hooks = null;

	/**
	 * Daily collection reconciliation scheduler.
	 *
	 * @var CollectionReconcileCron|null
	 */
	private $collection_reconcile_cron = null;

	/**
	 * Indexing settings service.
	 *
	 * @var Settings|null
	 */
	private $settings = null;

	/**
	 * REST controller for the wpe-kb/v1 routes.
	 *
	 * @var RestController|null
	 */
	private $rest = null;

	/**
	 * WP-Cron continuation for in-progress syncs.
	 *
	 * @var Cron|null
	 */
	private $cron = null;

	/**
	 * Constructor — private to enforce the singleton.
	 */
	private function __construct() {}

	/**
	 * Returns the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Register the public hook contract once.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;
		$this->hooks()->register();
		$this->collection_reconcile_cron()->register();
		$this->settings()->register();
		$this->cron()->register();

		add_action( 'rest_api_init', array( $this->rest(), 'register' ) );
	}

	/**
	 * Whether automatic indexing is enabled for the site.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return (bool) get_option( Hooks::OPTION_ENABLED, false );
	}

	/**
	 * Set the enabled toggle (non-autoloaded).
	 *
	 * @param bool $enabled Whether indexing is enabled.
	 *
	 * @return void
	 */
	public function set_enabled( bool $enabled ): void {
		update_option( Hooks::OPTION_ENABLED, $enabled, false );
	}

	/**
	 * REST client accessor.
	 *
	 * @return RestClient
	 */
	public function rest_client(): RestClient {
		if ( null === $this->rest_client ) {
			$this->rest_client = new RestClient();
		}

		return $this->rest_client;
	}

	/**
	 * Collection manager accessor.
	 *
	 * @return CollectionManager
	 */
	public function collections(): CollectionManager {
		if ( null === $this->collections ) {
			$this->collections = new CollectionManager(
				$this->rest_client(),
				$this->post_query(),
				$this->collection_metadata(),
				$this->collection_description()
			);
		}

		return $this->collections;
	}

	/**
	 * Collection description builder accessor.
	 *
	 * @return CollectionDescription
	 */
	public function collection_description(): CollectionDescription {
		if ( null === $this->collection_description ) {
			$this->collection_description = new CollectionDescription();
		}

		return $this->collection_description;
	}

	/**
	 * Structured collection metadata builder accessor.
	 *
	 * @return CollectionMetadata
	 */
	public function collection_metadata(): CollectionMetadata {
		if ( null === $this->collection_metadata ) {
			$this->collection_metadata = new CollectionMetadata();
		}

		return $this->collection_metadata;
	}

	/**
	 * Document builder accessor.
	 *
	 * @return DocumentBuilder
	 */
	public function document_builder(): DocumentBuilder {
		if ( null === $this->document_builder ) {
			$this->document_builder = new DocumentBuilder();
		}

		return $this->document_builder;
	}

	/**
	 * Post enumerator accessor.
	 *
	 * @return PostQuery
	 */
	public function post_query(): PostQuery {
		if ( null === $this->post_query ) {
			$this->post_query = new PostQuery();
		}

		return $this->post_query;
	}

	/**
	 * Sync state accessor.
	 *
	 * @return SyncState
	 */
	public function sync_state(): SyncState {
		if ( null === $this->sync_state ) {
			$this->sync_state = new SyncState();
		}

		return $this->sync_state;
	}

	/**
	 * Sync engine accessor.
	 *
	 * @return SyncEngine
	 */
	public function sync_engine(): SyncEngine {
		if ( null === $this->sync_engine ) {
			$this->sync_engine = new SyncEngine(
				$this->rest_client(),
				$this->collections(),
				$this->document_builder(),
				$this->post_query(),
				$this->sync_state()
			);
		}

		return $this->sync_engine;
	}

	/**
	 * Hook registrar accessor.
	 *
	 * @return Hooks
	 */
	public function hooks(): Hooks {
		if ( null === $this->hooks ) {
			$this->hooks = new Hooks( $this->sync_engine(), $this->post_query(), $this->collections() );
		}

		return $this->hooks;
	}

	/**
	 * Daily collection reconciliation scheduler accessor.
	 *
	 * @return CollectionReconcileCron
	 */
	public function collection_reconcile_cron(): CollectionReconcileCron {
		if ( null === $this->collection_reconcile_cron ) {
			$this->collection_reconcile_cron = new CollectionReconcileCron();
		}

		return $this->collection_reconcile_cron;
	}

	/**
	 * Indexing settings accessor.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		if ( null === $this->settings ) {
			$this->settings = new Settings();
		}

		return $this->settings;
	}

	/**
	 * REST controller accessor.
	 *
	 * @return RestController
	 */
	public function rest(): RestController {
		if ( null === $this->rest ) {
			$this->rest = new RestController( $this->settings() );
		}

		return $this->rest;
	}

	/**
	 * Cron continuation accessor.
	 *
	 * @return Cron
	 */
	public function cron(): Cron {
		if ( null === $this->cron ) {
			$this->cron = new Cron();
		}

		return $this->cron;
	}
}
