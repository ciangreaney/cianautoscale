<?php
/**
 * Owns the site's primary Knowledge Base collection identity.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Resolves (and creates, on first enable) the single KB collection a site
 * indexes into, and keeps it stable across reconnects.
 *
 * The gateway is the source of truth: the site's `kb_collection_id` (BEES-434)
 * is read on demand and bound at creation time via `set_primary`. A local,
 * non-autoloaded option caches the binding for fast reads and as a defensive
 * fallback. The collection name is derived deterministically from a site hash
 * so it can be re-discovered by name if needed.
 *
 * @since 0.1.0
 */
class CollectionManager {

	/**
	 * Non-autoloaded option storing the resolved binding.
	 *
	 * @var string
	 */
	const OPTION_BINDING = 'wpe_kb_sync_collection';

	/**
	 * Non-autoloaded option recording that the metadata backfill has run.
	 *
	 * Stores the schema version so reconciliation can be re-applied later if
	 * the rules change.
	 *
	 * @var string
	 */
	const OPTION_METADATA_RECONCILE_VERSION = 'wpe_kb_sync_collection_metadata_version';

	/**
	 * Current metadata-reconciliation schema version.
	 *
	 * @var string
	 */
	const METADATA_RECONCILE_VERSION = '1';

	/**
	 * Deterministic collection-name prefix.
	 *
	 * @var string
	 */
	const NAME_PREFIX = 'wpe-kb-';

	/**
	 * Length of the truncated site hash used in the collection name.
	 *
	 * @var int
	 */
	const HASH_LENGTH = 12;

	/**
	 * HTTP conflict status returned when a same-named collection already exists.
	 *
	 * @var int
	 */
	const HTTP_CONFLICT = 409;

	/**
	 * REST client.
	 *
	 * @var RestClient
	 */
	private $client;

	/**
	 * Post enumerator (resolves the indexed post types).
	 *
	 * @var PostQuery
	 */
	private $query;

	/**
	 * Grounding-description builder.
	 *
	 * @var CollectionDescription
	 */
	private $description;

	/**
	 * Structured metadata builder (site + post-type labels).
	 *
	 * @var CollectionMetadata
	 */
	private $metadata;

	/**
	 * Constructor.
	 *
	 * @param RestClient                 $client      REST client.
	 * @param PostQuery|null             $query       Post enumerator. Defaults to a new instance.
	 * @param CollectionMetadata|null    $metadata    Metadata builder. Defaults to a new instance.
	 * @param CollectionDescription|null $description Description builder. Defaults to a new instance.
	 */
	public function __construct( RestClient $client, ?PostQuery $query = null, ?CollectionMetadata $metadata = null, ?CollectionDescription $description = null ) {
		$this->client      = $client;
		$this->query       = $query ?? new PostQuery();
		$this->metadata    = $metadata ?? new CollectionMetadata();
		$this->description = $description ?? new CollectionDescription();
	}

	/**
	 * Resolve the site's primary collection ID, creating it if necessary.
	 *
	 * @return string|WP_Error Collection ID on success, WP_Error on failure.
	 */
	public function ensure() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$project_id = $this->project_id();
		$primary    = $this->client->get_primary_collection_id();

		if ( Debug::enabled() ) {
			$cached_binding = $this->binding();
			Debug::log(
				'collection.ensure',
				array(
					'project'     => $project_id,
					'primary'     => is_wp_error( $primary ) ? 'err:' . $primary->get_error_code() : (string) $primary,
					'cached'      => $cached_binding['collection_id'],
					'cached_proj' => $cached_binding['project_id'],
				)
			);
		}

		if ( ! is_wp_error( $primary ) && '' !== $primary ) {
			$this->store( $primary, $project_id );
			return $primary;
		}

		// A WP_Error here (e.g. a transient gateway/network failure) is
		// deliberately not returned: we fall through to the cached binding so an
		// already-bound site keeps working offline. With no usable cache we then
		// attempt create(), whose own WP_Error surfaces the failure to the caller.
		$cached = $this->binding();
		if ( '' !== $cached['collection_id'] && $cached['project_id'] === $project_id ) {
			return $cached['collection_id'];
		}

		return $this->create( $project_id );
	}

	/**
	 * Return the cached collection ID without any network call.
	 *
	 * @return string Collection ID, or empty string when unbound.
	 */
	public function collection_id(): string {
		return $this->binding()['collection_id'];
	}

	/**
	 * Forget the local binding (e.g. after the collection is deleted).
	 *
	 * @return void
	 */
	public function clear(): void {
		delete_option( self::OPTION_BINDING );

		// An unbound collection has nothing to reconcile, so drop the daily
		// repair event instead of letting it fire (as a no-op) forever after a
		// disconnect or full empty. CollectionReconcileCron re-arms it on the
		// next request once a collection is bound again.
		wp_clear_scheduled_hook( CollectionReconcileCron::HOOK );
	}

	/**
	 * Refresh the bound collection's grounding description.
	 *
	 * Retains the pre-metadata behavior while older gateway/plugin versions may
	 * still consume the description field.
	 *
	 * @return bool|WP_Error True on success, false when unbound, WP_Error on failure.
	 */
	public function refresh_description() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection_id = $this->collection_id();

		if ( '' === $collection_id ) {
			return false;
		}

		$response = $this->client->update_collection(
			$collection_id,
			array( 'description' => $this->build_description() )
		);

		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Refresh the bound collection's structured metadata and legacy description.
	 *
	 * Rebuilds the metadata payload (site + post-type labels) from the current
	 * WordPress state and pushes it with the description retained from the
	 * pre-metadata behavior. Intended to be called when indexing settings change.
	 *
	 * @return bool|WP_Error True on success, false when no collection is bound, WP_Error on failure.
	 */
	public function refresh_metadata() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection_id = $this->collection_id();

		if ( '' === $collection_id ) {
			return false;
		}

		$metadata = $this->build_metadata();
		if ( empty( $metadata ) ) {
			// Nothing structured to push (no site fields, no indexed post
			// types).
			return true;
		}

		$response = $this->client->update_collection(
			$collection_id,
			array(
				'description' => $this->build_description(),
				'metadata'    => $metadata,
			)
		);

		return is_wp_error( $response ) ? $response : true;
	}

	/**
	 * Whether the gateway's stored metadata differs from the local payload.
	 *
	 * @return bool|WP_Error True when a PATCH is needed, false when already in
	 *                       sync or when no collection is bound, WP_Error on
	 *                       gateway failure.
	 */
	public function metadata_is_stale() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection_id = $this->collection_id();

		if ( '' === $collection_id ) {
			return false;
		}

		$response = $this->client->get_collection( $collection_id );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$stored = array();
		if ( isset( $response['metadata'] ) && is_array( $response['metadata'] ) ) {
			$stored = $response['metadata'];
		}

		return ! $this->metadata_matches( $this->build_metadata(), $stored );
	}

	/**
	 * Backfill collection metadata when the gateway copy is stale.
	 *
	 * Intended for one-shot upgrade reconciliation (BEES-556): compares the
	 * stored metadata with the locally-built payload and PATCHes only when they
	 * differ.
	 *
	 * @return bool|WP_Error True when fresh or successfully patched, false when
	 *                       no collection is bound, WP_Error on failure.
	 */
	public function reconcile_metadata() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express bool|WP_Error as a native union return type.
		$collection_id = $this->collection_id();

		if ( '' === $collection_id ) {
			return false;
		}

		$stale = $this->metadata_is_stale();

		if ( is_wp_error( $stale ) ) {
			return $stale;
		}

		if ( ! $stale ) {
			return true;
		}

		return $this->refresh_metadata();
	}

	/**
	 * Whether the one-shot metadata backfill has already completed.
	 *
	 * @return bool
	 */
	public function metadata_reconcile_complete(): bool {
		return self::METADATA_RECONCILE_VERSION === (string) get_option( self::OPTION_METADATA_RECONCILE_VERSION, '' );
	}

	/**
	 * Record that the metadata backfill completed successfully.
	 *
	 * @return void
	 */
	public function mark_metadata_reconciled(): void {
		// PHP-46: not autoloaded — only consulted until the backfill completes.
		update_option( self::OPTION_METADATA_RECONCILE_VERSION, self::METADATA_RECONCILE_VERSION, false );
	}

	/**
	 * Compare two metadata payloads after normalising key order.
	 *
	 * @param array<string, mixed> $expected Locally-built metadata.
	 * @param array<string, mixed> $stored   Gateway metadata.
	 *
	 * @return bool True when the payloads are equivalent.
	 */
	public function metadata_matches( array $expected, array $stored ): bool {
		return CollectionMetadataNormalizer::normalize( $expected ) === CollectionMetadataNormalizer::normalize( $stored );
	}

	/**
	 * Build the structured metadata payload (site + post-type labels)
	 * from the current WordPress state.
	 *
	 * @return array<string, mixed> Metadata payload.
	 */
	private function build_metadata(): array {
		return $this->metadata->build( $this->query->indexable_post_types() );
	}

	/**
	 * Build the grounding description from the current indexed post types.
	 *
	 * @return string Description.
	 */
	private function build_description(): string {
		return $this->description->build( $this->query->indexable_post_types() );
	}

	/**
	 * Create the primary collection (or adopt an existing same-named one).
	 *
	 * @param string $project_id The current project ID.
	 *
	 * @return string|WP_Error Collection ID on success, WP_Error on failure.
	 */
	private function create( string $project_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$name     = $this->collection_name();
		$response = $this->client->create_collection( $name, true, $this->build_description(), $this->build_metadata() );

		if ( is_wp_error( $response ) ) {
			$data   = $response->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

			if ( self::HTTP_CONFLICT === $status ) {
				return $this->adopt_by_name( $name, $project_id );
			}

			return $response;
		}

		$id = isset( $response['id'] ) ? (string) $response['id'] : '';

		if ( '' === $id ) {
			return new WP_Error(
				'wpe_kb_sync_collection_missing_id',
				__( 'The Knowledge Base did not return a collection ID.', 'wpe-kb-sync' )
			);
		}

		$this->store( $id, $project_id );

		return $id;
	}

	/**
	 * Adopt an existing collection that matches the deterministic name.
	 *
	 * @param string $name       The deterministic collection name.
	 * @param string $project_id The current project ID.
	 *
	 * @return string|WP_Error Collection ID on success, WP_Error on failure.
	 */
	private function adopt_by_name( string $name, string $project_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$response = $this->client->list_collections();

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// The gateway returns the list under `collections` (see the
		// ListCollectionsResponse schema); tolerate a `data` envelope as a
		// fallback. Reading only `data` here meant a 409-conflict adoption never
		// found the existing collection and always failed with
		// wpe_kb_sync_collection_not_found.
		if ( isset( $response['collections'] ) && is_array( $response['collections'] ) ) {
			$collections = $response['collections'];
		} elseif ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			$collections = $response['data'];
		} else {
			$collections = array();
		}

		foreach ( $collections as $collection ) {
			if ( isset( $collection['name'], $collection['id'] ) && $name === $collection['name'] ) {
				$id = (string) $collection['id'];
				$this->store( $id, $project_id );
				return $id;
			}
		}

		return new WP_Error(
			'wpe_kb_sync_collection_not_found',
			__( 'Could not locate the existing Knowledge Base collection for this site.', 'wpe-kb-sync' )
		);
	}

	/**
	 * Build the deterministic collection name for this site.
	 *
	 * Public so callers (e.g. a full reset) can scope operations to this site's
	 * own collection rather than every collection in the shared project.
	 *
	 * @return string Collection name.
	 */
	public function collection_name(): string {
		return self::NAME_PREFIX . $this->site_hash();
	}

	/**
	 * Derive a stable site hash from account, project, and site URL.
	 *
	 * @return string Truncated hex hash.
	 */
	private function site_hash(): string {
		$account_id = (string) get_option( 'wpe_auth_account_id', '' );
		$site_url   = class_exists( '\WpeAuthCore' )
			? (string) \WpeAuthCore::canonical_site_url()
			: (string) get_option( 'siteurl', '' );

		$seed = implode( '|', array( $account_id, $this->project_id(), $site_url ) );

		return substr( sha1( $seed ), 0, self::HASH_LENGTH );
	}

	/**
	 * Resolve the current project ID.
	 *
	 * @return string Project ID, or empty string when unset.
	 */
	private function project_id(): string {
		if ( function_exists( 'wpe_auth_get_project_id' ) ) {
			return (string) wpe_auth_get_project_id();
		}

		return (string) get_option( 'wpe_auth_project_id', '' );
	}

	/**
	 * Read the stored binding, normalised to a fixed shape.
	 *
	 * Public so consumers (e.g. the settings debug panel) can inspect the
	 * site's collection binding without a network call.
	 *
	 * @return array{collection_id: string, project_id: string, site_hash: string}
	 */
	public function binding(): array {
		$stored = get_option( self::OPTION_BINDING, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return array(
			'collection_id' => isset( $stored['collection_id'] ) ? (string) $stored['collection_id'] : '',
			'project_id'    => isset( $stored['project_id'] ) ? (string) $stored['project_id'] : '',
			'site_hash'     => isset( $stored['site_hash'] ) ? (string) $stored['site_hash'] : '',
		);
	}

	/**
	 * Persist the binding (non-autoloaded).
	 *
	 * @param string $collection_id The resolved collection ID.
	 * @param string $project_id    The project the collection belongs to.
	 *
	 * @return void
	 */
	private function store( string $collection_id, string $project_id ): void {
		if ( Debug::enabled() ) {
			$existing = get_option( self::OPTION_BINDING, array() );
			$old_id   = is_array( $existing ) && isset( $existing['collection_id'] ) ? (string) $existing['collection_id'] : '';

			Debug::log(
				'collection.store',
				array(
					'new'     => $collection_id,
					'old'     => $old_id,
					'project' => $project_id,
					'changed' => $old_id !== $collection_id,
				)
			);
		}

		update_option(
			self::OPTION_BINDING,
			array(
				'collection_id' => $collection_id,
				'project_id'    => $project_id,
				'site_hash'     => $this->site_hash(),
			),
			false
		);
	}
}
