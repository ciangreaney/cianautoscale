<?php
/**
 * Thin REST client for the managed Knowledge Base API (`/v1/kb`).
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

use WP_Error;

/**
 * Wraps the gateway's Knowledge Base endpoints.
 *
 * All transport, bearer-token management, the `WPEngine-Project` header, and
 * 401/403 refresh are delegated to wpe-auth-core's `wpe_auth_api_request()`.
 * This client only builds request shapes and maps responses to either a decoded
 * body array or a {@see WP_Error}. It never logs request/response bodies or
 * tokens (PHP-38).
 *
 * @since 0.1.0
 */
class RestClient {

	/**
	 * Lowest 2xx status treated as success.
	 *
	 * @var int
	 */
	const HTTP_OK = 200;

	/**
	 * First status above the 2xx success range.
	 *
	 * @var int
	 */
	const HTTP_MULTIPLE_CHOICES = 300;

	/**
	 * Default request timeout in seconds.
	 *
	 * @var int
	 */
	const TIMEOUT_DEFAULT = 15;

	/**
	 * Timeout for bulk indexing in seconds.
	 *
	 * @var int
	 */
	const TIMEOUT_BULK = 30;

	/**
	 * Optional gateway base URL override (used in tests). Null resolves at runtime.
	 *
	 * @var string|null
	 */
	private $gateway_url;

	/**
	 * Optional User-Agent override. Null builds one from the plugin slug/version.
	 *
	 * @var string|null
	 */
	private $user_agent;

	/**
	 * Constructor.
	 *
	 * @param string|null $gateway_url Optional gateway base URL. Defaults to WpeAuthCore::gateway_url().
	 * @param string|null $user_agent  Optional User-Agent string.
	 */
	public function __construct( ?string $gateway_url = null, ?string $user_agent = null ) {
		$this->gateway_url = $gateway_url;
		$this->user_agent  = $user_agent;
	}

	/**
	 * Create a collection, optionally marking it as the site's primary KB
	 * collection and seeding its grounding description + structured metadata.
	 *
	 * @param string               $name        Collection name (unique per project).
	 * @param bool                 $set_primary Whether to bind it as the site's primary collection.
	 * @param string               $description Optional grounding description for the LLM.
	 * @param array<string, mixed> $metadata    Optional structured metadata (site + post-type labels).
	 *
	 * @return array<string, mixed>|WP_Error Decoded collection on success, WP_Error on failure.
	 */
	public function create_collection( string $name, bool $set_primary = false, string $description = '', array $metadata = array() ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$body = array( 'name' => $name );

		if ( $set_primary ) {
			$body['set_primary'] = true;
		}

		if ( '' !== $description ) {
			$body['description'] = $description;
		}

		if ( array() !== $metadata ) {
			$body['metadata'] = $metadata;
		}

		return $this->request( 'POST', '/v1/kb/collections', $body, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Update mutable fields on a collection (e.g. its grounding description).
	 *
	 * @param string               $collection_id Collection ID.
	 * @param array<string, mixed> $fields        Fields to update.
	 *
	 * @return array<string, mixed>|WP_Error Decoded collection on success, WP_Error on failure.
	 */
	public function update_collection( string $collection_id, array $fields ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request(
			'PATCH',
			'/v1/kb/collections/' . rawurlencode( $collection_id ),
			$fields,
			self::TIMEOUT_DEFAULT
		);
	}

	/**
	 * List the collections visible to the authenticated caller's project.
	 *
	 * @return array<string, mixed>|WP_Error Decoded list response on success, WP_Error on failure.
	 */
	public function list_collections() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'GET', '/v1/kb/collections', null, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Fetch a single collection by ID.
	 *
	 * @param string $collection_id Collection ID.
	 *
	 * @return array<string, mixed>|WP_Error Decoded collection on success, WP_Error on failure.
	 */
	public function get_collection( string $collection_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'GET', '/v1/kb/collections/' . rawurlencode( $collection_id ), null, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Delete (truncate) a collection.
	 *
	 * @param string $collection_id Collection ID.
	 *
	 * @return array<string, mixed>|WP_Error Empty array on success, WP_Error on failure.
	 */
	public function delete_collection( string $collection_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request( 'DELETE', '/v1/kb/collections/' . rawurlencode( $collection_id ), null, self::TIMEOUT_DEFAULT );
	}

	/**
	 * Index (upsert) a single document.
	 *
	 * @param string               $collection_id Collection ID.
	 * @param array<string, mixed> $document      Document payload (see DocumentBuilder).
	 *
	 * @return array<string, mixed>|WP_Error Decoded index result on success, WP_Error on failure.
	 */
	public function index_document( string $collection_id, array $document ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request(
			'POST',
			'/v1/kb/collections/' . rawurlencode( $collection_id ) . '/documents',
			$document,
			self::TIMEOUT_DEFAULT
		);
	}

	/**
	 * Bulk index (upsert) up to 100 documents.
	 *
	 * @param string                           $collection_id Collection ID.
	 * @param array<int, array<string, mixed>> $documents Documents to index.
	 *
	 * @return array<string, mixed>|WP_Error Decoded bulk result on success, WP_Error on failure.
	 */
	public function bulk_index_documents( string $collection_id, array $documents ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request(
			'POST',
			'/v1/kb/collections/' . rawurlencode( $collection_id ) . '/documents/bulk',
			array( 'documents' => array_values( $documents ) ),
			self::TIMEOUT_BULK
		);
	}

	/**
	 * Delete a single document by ID.
	 *
	 * @param string $collection_id Collection ID.
	 * @param string $document_id   Document ID.
	 *
	 * @return array<string, mixed>|WP_Error Empty array on success, WP_Error on failure.
	 */
	public function delete_document( string $collection_id, string $document_id ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		return $this->request(
			'DELETE',
			'/v1/kb/collections/' . rawurlencode( $collection_id ) . '/documents/' . rawurlencode( $document_id ),
			null,
			self::TIMEOUT_DEFAULT
		);
	}

	/**
	 * Search the collection for the given query.
	 *
	 * @param string   $collection_id Collection ID.
	 * @param string   $query         Search query text.
	 * @param int|null $top_n         Optional maximum number of results.
	 *
	 * @return array<string, mixed>|WP_Error Decoded search response (citations) on success, WP_Error on failure.
	 */
	public function search_collection( string $collection_id, string $query, ?int $top_n = null ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$body = array( 'query' => $query );

		if ( null !== $top_n ) {
			$body['top_n'] = $top_n;
		}

		return $this->request(
			'POST',
			'/v1/kb/collections/' . rawurlencode( $collection_id ) . '/search',
			$body,
			self::TIMEOUT_DEFAULT
		);
	}

	/**
	 * Fetch the authenticated site's record from the gateway.
	 *
	 * Reads `GET /v1/sites/{id}` where `{id}` is the stable site ID when stored,
	 * falling back to the OAuth client ID. The response includes the site's primary
	 * `kb_collection_id` when one is bound, alongside client_id, account_id,
	 * project_id, site_url, and status.
	 *
	 * @return array<string, mixed>|WP_Error Decoded site object on success, WP_Error on failure.
	 */
	public function get_site() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		$stored_site_id = $this->site_id();
		$identifier     = '' !== $stored_site_id ? $stored_site_id : $this->site_client_id();

		if ( '' === $identifier ) {
			return new WP_Error(
				'wpe_kb_sync_no_client_id',
				__( 'The site is not connected to WP Engine.', 'wpe-kb-sync' )
			);
		}

		$result = $this->request( 'GET', '/v1/sites/' . rawurlencode( $identifier ), null, self::TIMEOUT_DEFAULT );

		// Upgrade path: the first lookup for a site registered before stable IDs
		// existed goes out by client_id; persist the ID the gateway answers with
		// so every later call addresses the site directly.
		$this->maybe_store_site_id( $result );

		return $result;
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

		$current_client = $this->site_client_id();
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

	/**
	 * Read the authenticated site's primary KB collection ID.
	 *
	 * Reads the site record (see {@see RestClient::get_site()}) and returns its
	 * `kb_collection_id` (BEES-434). Returns an empty string when the site has
	 * no primary binding, or a WP_Error when the site's client_id is unknown.
	 *
	 * @return string|WP_Error Collection ID (or empty string) on success, WP_Error on failure.
	 */
	public function get_primary_collection_id() { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express string|WP_Error as a native union return type.
		$response = $this->get_site();

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return isset( $response['kb_collection_id'] ) ? (string) $response['kb_collection_id'] : '';
	}

	/**
	 * Build and dispatch an authenticated request, mapping the response.
	 *
	 * @param string                    $method  HTTP method.
	 * @param string                    $path    Path beneath the gateway base URL.
	 * @param array<string, mixed>|null $body    Optional JSON body.
	 * @param int                       $timeout Request timeout in seconds.
	 *
	 * @return array<string, mixed>|WP_Error Decoded body on 2xx, WP_Error otherwise.
	 */
	private function request( string $method, string $path, ?array $body, int $timeout ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( ! function_exists( 'wpe_auth_api_request' ) ) {
			return new WP_Error(
				'wpe_kb_sync_auth_unavailable',
				__( 'The WP Engine connection library is unavailable.', 'wpe-kb-sync' )
			);
		}

		$base = $this->base_url();

		if ( '' === $base ) {
			return new WP_Error(
				'wpe_kb_sync_no_gateway',
				__( 'The AI gateway URL is not configured.', 'wpe-kb-sync' )
			);
		}

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'Content-Type' => 'application/json',
				'User-Agent'   => $this->user_agent(),
			),
		);

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		return $this->interpret( wpe_auth_api_request( $base . $path, $args ) );
	}

	/**
	 * Map a wpe_auth_api_request() result to a body array or WP_Error.
	 *
	 * @param array<string, mixed>|WP_Error $response The raw request result.
	 *
	 * @return array<string, mixed>|WP_Error Decoded body on 2xx, WP_Error otherwise.
	 */
	private function interpret( $response ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$status = isset( $response['status'] ) ? (int) $response['status'] : 0;
		$body   = isset( $response['body'] ) ? $response['body'] : null;

		if ( $status < self::HTTP_OK || $status >= self::HTTP_MULTIPLE_CHOICES ) {
			return new WP_Error(
				'wpe_kb_sync_http_error',
				sprintf(
					/* translators: %d: HTTP status code. */
					__( 'Knowledge Base request failed (HTTP %d).', 'wpe-kb-sync' ),
					$status
				),
				array( 'status' => $status )
			);
		}

		// Contract: wpe_auth_api_request() always returns the body pre-decoded
		// (an associative array for JSON responses). A non-array here means an
		// empty/no-content 2xx, normalised to an empty array. If that contract
		// ever changes to a raw JSON string, decode it here — otherwise callers
		// like CollectionManager::create() that read $response['id'] would break.
		return is_array( $body ) ? $body : array();
	}

	/**
	 * Resolve this site's gateway-assigned stable site ID.
	 *
	 * Mirrors {@see RestClient::site_client_id()}: prefer the connection
	 * library's accessor, falling back to the option so an ID persisted by a
	 * newer copy is still honoured when the loaded auth library predates the
	 * accessor — otherwise this class would write a key it refuses to read.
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
	 * Resolve this site's gateway client_id.
	 *
	 * Prefers the connection library's accessor when available, falling back to
	 * the stored option (mirroring CollectionManager's project resolution) so the
	 * value is available without the function loaded.
	 *
	 * @return string The client_id, or empty string when the site is unregistered.
	 */
	private function site_client_id(): string {
		if ( function_exists( 'wpe_auth_get_client_id' ) ) {
			return (string) wpe_auth_get_client_id();
		}

		return (string) get_option( 'wpe_auth_client_id', '' );
	}

	/**
	 * Resolve the gateway base URL without a trailing slash.
	 *
	 * @return string Base URL, or empty string when unavailable.
	 */
	private function base_url(): string {
		if ( null !== $this->gateway_url ) {
			return rtrim( $this->gateway_url, '/' );
		}

		if ( class_exists( '\WpeAuthCore' ) ) {
			return rtrim( (string) \WpeAuthCore::gateway_url(), '/' );
		}

		return '';
	}

	/**
	 * Resolve the User-Agent string for gateway requests.
	 *
	 * @return string User-Agent value.
	 */
	private function user_agent(): string {
		if ( null !== $this->user_agent ) {
			return $this->user_agent;
		}

		if ( function_exists( 'wpe_auth_build_user_agent' ) ) {
			$version = defined( 'WPE_KB_SYNC_VERSION' ) ? (string) WPE_KB_SYNC_VERSION : '0.0.0';

			return wpe_auth_build_user_agent( 'wpe-kb-sync', $version );
		}

		return 'wpe-kb-sync';
	}
}
