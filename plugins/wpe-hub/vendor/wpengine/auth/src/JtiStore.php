<?php
/**
 * Single-use jti (JWT ID) tracking for gateway-signed run tokens.
 *
 * WordPress's default object cache is non-persistent and scoped to a single
 * request, so it cannot provide real cross-request atomicity by itself — and
 * this system explicitly supports arbitrary, non-WP-Engine-hosted sites where
 * a persistent object cache cannot be assumed. A dedicated DB table with a
 * unique-constraint insert is therefore the baseline mechanism everywhere;
 * wp_cache_add() is used only as a faster path when a persistent object cache
 * is positively detected.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Class JtiStore
 */
class JtiStore {

	/**
	 * Current table schema version. Bump when the table shape changes, and
	 * add a migration branch in maybe_upgrade_schema().
	 *
	 * @var string
	 */
	const SCHEMA_VERSION = '1';

	/**
	 * Object cache group used for the wp_cache_add() fast path.
	 *
	 * @var string
	 */
	const CACHE_GROUP = 'power_auth_gateway_jti';

	/**
	 * Whether ensure_table() has already run this request.
	 *
	 * @var bool
	 */
	private $table_ensured = false;

	/**
	 * Return the fully-qualified table name for the current site.
	 *
	 * @return string
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'power_auth_gateway_jti';
	}

	/**
	 * Create (or upgrade) the jti table. Idempotent — safe to call on every
	 * plugin activation, per PHP-34.
	 *
	 * @return void
	 */
	public function activate() {
		if ( self::SCHEMA_VERSION === get_option( 'power_auth_jti_table_version', '' ) ) {
			return;
		}

		global $wpdb;

		// dbDelta() lives in wp-admin/includes/upgrade.php, which is not loaded
		// on a normal front-end request; require it only when it isn't already
		// available (this also lets the unit-test harness supply a stub).
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		$table_name      = $this->table_name();
		$charset_collate = $wpdb->get_charset_collate();

		// jti is case-sensitive base64url (RawURLEncoding). Pin the column to a
		// binary, case-sensitive collation so the PRIMARY KEY enforces exact,
		// single-use jti uniqueness — under the DB default (often a
		// case-insensitive collation like utf8mb4_general_ci) two distinct jtis
		// differing only in letter case would collide, rejecting a legitimate
		// token as a replay.
		$sql = "CREATE TABLE {$table_name} (
			jti VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			expires_at DATETIME NOT NULL,
			PRIMARY KEY  (jti),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		dbDelta( $sql );

		// Only record the schema version once the table genuinely exists.
		// Otherwise a host that could not create the table (e.g. no CREATE
		// privilege) would short-circuit ensure_table() forever, permanently
		// failing every gateway-token replay check. Leaving the version unset
		// lets a later request retry once the table can be created.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Table-existence check by exact name ($wpdb->prefix + a hardcoded literal), not user input.
		if ( $table_name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) ) {
			update_option( 'power_auth_jti_table_version', self::SCHEMA_VERSION, false );
		}
	}

	/**
	 * Lazily ensure the table exists, at most once per request, at the point
	 * of use rather than on every plugin load — so the vast majority of
	 * requests (which never verify a gateway token) do no table work at all.
	 * activate() is idempotent and self-heals a stale schema left by, e.g., a
	 * Composer version bump that shipped a schema change without reactivation.
	 *
	 * @return void
	 */
	private function ensure_table() {
		if ( $this->table_ensured ) {
			return;
		}

		$this->activate();
		$this->table_ensured = true;
	}

	/**
	 * Drop the jti table. Called from plugin uninstall cleanup (PHP-60).
	 *
	 * @return void
	 */
	public function uninstall() {
		global $wpdb;

		$table_name = $this->table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall-time table drop; table name is not user input and cannot be a prepared placeholder.
		$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );

		delete_option( 'power_auth_jti_table_version' );
	}

	/**
	 * Atomically check whether $jti has been seen before and, if not, record
	 * it as consumed. This is the single-use replay guard: a naive
	 * read-then-write check would be a race condition letting two
	 * near-simultaneous replays both pass, so the unique-constraint INSERT
	 * itself is the atomic check-and-set primitive — never a separate SELECT
	 * followed by an INSERT.
	 *
	 * @param string $jti     Token ID to check and consume.
	 * @param int    $ttl_sec How long this jti should be retained after being
	 *                        seen, in seconds — matches the token's own TTL.
	 *
	 * @return bool True if this is the first time $jti has been presented
	 *              (request may proceed); false if it was already consumed
	 *              (reject as a replay).
	 */
	public function check_and_consume( string $jti, int $ttl_sec ): bool {
		if ( '' === $jti ) {
			return false;
		}

		// Fast path only when a persistent object cache is positively
		// detected — never the sole mechanism, since a naive per-request
		// cache would provide no real cross-request atomicity. Short-circuit
		// evaluation means wp_cache_add() only runs once the external cache is
		// confirmed present. A cache miss/failure falls through to the DB path
		// rather than trusting a cache-only "not seen" result, so a flaky or
		// partially-configured external cache can't silently disable replay
		// protection.
		if ( wp_using_ext_object_cache() && ! wp_cache_add( $jti, 1, self::CACHE_GROUP, $ttl_sec ) ) {
			return false;
		}

		$this->ensure_table();

		global $wpdb;

		$table_name = $this->table_name();
		$expires_at = gmdate( 'Y-m-d H:i:s', time() + $ttl_sec );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic INSERT relying on the jti PRIMARY KEY as the check-and-set primitive; no WP API equivalent.
		$inserted = $wpdb->insert(
			$table_name,
			array(
				'jti'        => $jti,
				'expires_at' => $expires_at,
			),
			array( '%s', '%s' )
		);

		$this->maybe_prune_expired();

		return false !== $inserted && $wpdb->rows_affected > 0;
	}

	/**
	 * Opportunistically prune expired rows on a small fraction of calls.
	 *
	 * WP-Cron cannot be relied on alone to keep this table bounded — it is
	 * unreliable on low-traffic sites and disabled entirely where
	 * DISABLE_WP_CRON is set — so pruning also happens inline here rather
	 * than exclusively via a scheduled job.
	 *
	 * @return void
	 */
	private function maybe_prune_expired() {
		// Prune on ~1/50 of calls: bounds table growth without adding a
		// DELETE to every single request on high-traffic sites.
		if ( 0 !== wp_rand( 0, 49 ) ) {
			return;
		}

		global $wpdb;

		$table_name = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opportunistic pruning of expired rows; no WP API equivalent.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table_name} WHERE expires_at < %s LIMIT 500", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is not user input; interpolated separately from the prepared value.
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}
}
