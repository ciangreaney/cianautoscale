<?php
/**
 * Persists audit events to a dedicated WordPress DB table.
 *
 * WordPress is the system of record for what actually happened on a given
 * site — ai-gateway's own logs cannot serve as independent evidence of what
 * a token was used for if ai-gateway itself is ever the thing under
 * investigation. This listens on the two audit action hooks
 * (wpe_auth_gateway_ability_used, wpe_auth_gateway_consent_attempt) fired by
 * GatewayVerifier and Consent, and writes every
 * attempt — success or failure — to a queryable table so a WP-admin page can
 * list them.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Class AuditLog
 */
class AuditLog {

	/**
	 * Current table schema version.
	 *
	 * @var string
	 */
	const SCHEMA_VERSION = '1';

	/**
	 * Whether ensure_table() has already run this request.
	 *
	 * @var bool
	 */
	private $table_ensured = false;

	/**
	 * Event type: an ability list/run execution attempt.
	 *
	 * @var string
	 */
	const EVENT_ABILITY_USED = 'ability_used';

	/**
	 * Event type: a "Connect WordPress Account" consent bind attempt.
	 *
	 * @var string
	 */
	const EVENT_CONSENT_ATTEMPT = 'consent_attempt';

	/**
	 * Maximum number of rows retained. Oldest rows beyond this are pruned
	 * opportunistically, the same "no scheduled job as the sole mechanism"
	 * approach as the jti store, since WP-Cron cannot be relied on alone.
	 *
	 * @var int
	 */
	const MAX_ROWS = 10000;

	/**
	 * Maximum rows deleted per prune statement, matching the jti store batch cap.
	 *
	 * @var int
	 */
	const PRUNE_BATCH_SIZE = 500;

	/**
	 * Maximum delete batches run per maybe_prune() call so a large backlog
	 * is drained across multiple opportunistic calls instead of one request.
	 *
	 * @var int
	 */
	const MAX_PRUNE_BATCHES_PER_CALL = 5;

	/**
	 * VARCHAR column widths — keep insert payloads within schema limits so
	 * STRICT_TRANS_TABLES hosts do not silently drop audit rows.
	 */
	const MAX_EVENT_TYPE_LENGTH = 32;

	const MAX_ROUTE_TYPE_LENGTH = 16;

	const MAX_ABILITY_NAME_LENGTH = 255;

	const MAX_WPE_USER_SUBJECT_LENGTH = 191;

	const MAX_REASON_LENGTH = 191;

	/**
	 * Return the fully-qualified table name for the current site.
	 *
	 * @return string
	 */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'power_auth_gateway_audit_log';
	}

	/**
	 * Register the audit-hook listeners. Separate from the schema-creation
	 * activation step so tests can attach the listeners without touching the
	 * database.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'wpe_auth_gateway_ability_used', array( $this, 'record_ability_used' ) );
		add_action( 'wpe_auth_gateway_consent_attempt', array( $this, 'record_consent_attempt' ) );
	}

	/**
	 * Create (or upgrade) the audit log table. Idempotent.
	 *
	 * @return void
	 */
	public function activate() {
		if ( self::SCHEMA_VERSION === get_option( 'power_auth_audit_log_table_version', '' ) ) {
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

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_type VARCHAR(32) NOT NULL,
			success TINYINT(1) NOT NULL,
			wp_user_id BIGINT UNSIGNED NULL,
			route_type VARCHAR(16) NULL,
			ability_name VARCHAR(255) NULL,
			wpe_user_subject VARCHAR(191) NULL,
			reason VARCHAR(191) NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY event_type (event_type)
		) {$charset_collate};";

		dbDelta( $sql );

		// Only record the schema version once the table genuinely exists. On a
		// host whose DB user lacks CREATE privilege, dbDelta() cannot create the
		// table; recording the version anyway would make ensure_table()
		// short-circuit forever and silently disable all audit logging. Leaving
		// the version unset lets a later request retry once the table can be
		// created.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Table-existence check by exact name ($wpdb->prefix + a hardcoded literal), not user input.
		if ( $table_name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) ) {
			update_option( 'power_auth_audit_log_table_version', self::SCHEMA_VERSION, false );
		}
	}

	/**
	 * Lazily ensure the table exists, at most once per request, at the point
	 * of use rather than on every plugin load. activate() is idempotent and
	 * self-heals a stale schema left by, e.g., a Composer version bump that
	 * shipped a schema change without reactivation.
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
	 * Drop the audit log table. Called from plugin uninstall cleanup.
	 *
	 * @return void
	 */
	public function uninstall() {
		global $wpdb;

		$table_name = $this->table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall-time table drop; table name is $wpdb->prefix + a hardcoded literal, not user input, and cannot be a prepared placeholder.
		$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );

		delete_option( 'power_auth_audit_log_table_version' );
	}

	/**
	 * Record an ability execution attempt (list/run).
	 *
	 * @param array<string, mixed> $context {success, route_type, ability_name, wp_user_id, reason, time}.
	 *
	 * @return void
	 */
	public function record_ability_used( array $context ) {
		$this->insert(
			array(
				'event_type'   => self::EVENT_ABILITY_USED,
				'success'      => ! empty( $context['success'] ) ? 1 : 0,
				'wp_user_id'   => isset( $context['wp_user_id'] ) ? (int) $context['wp_user_id'] : null,
				'route_type'   => isset( $context['route_type'] ) ? (string) $context['route_type'] : '',
				'ability_name' => isset( $context['ability_name'] ) ? (string) $context['ability_name'] : '',
				'reason'       => isset( $context['reason'] ) ? (string) $context['reason'] : '',
			)
		);
	}

	/**
	 * Record a "Connect WordPress Account" consent bind attempt.
	 *
	 * @param array<string, mixed> $context {success, wpe_user_subject, wp_user_id, reason, time}.
	 *
	 * @return void
	 */
	public function record_consent_attempt( array $context ) {
		$this->insert(
			array(
				'event_type'       => self::EVENT_CONSENT_ATTEMPT,
				'success'          => ! empty( $context['success'] ) ? 1 : 0,
				'wp_user_id'       => isset( $context['wp_user_id'] ) && '' !== $context['wp_user_id'] ? (int) $context['wp_user_id'] : null,
				'wpe_user_subject' => isset( $context['wpe_user_subject'] ) ? (string) $context['wpe_user_subject'] : '',
				'reason'           => isset( $context['reason'] ) ? (string) $context['reason'] : '',
			)
		);
	}

	/**
	 * Return the most recent audit log entries, newest first.
	 *
	 * @param int $limit Maximum rows to return.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function recent_entries( int $limit = 100 ): array {
		$this->ensure_table();

		global $wpdb;

		$table_name = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading recent audit rows for the admin display; no WP API equivalent.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, event_type, success, wp_user_id, route_type, ability_name, wpe_user_subject, reason, created_at FROM {$table_name} ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is not user input; interpolated separately from the prepared LIMIT value.
				max( 1, $limit )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Insert one audit row, stamping created_at, and opportunistically prune
	 * old rows once the table exceeds MAX_ROWS.
	 *
	 * @param array<string, mixed> $fields Column values (created_at is added here).
	 *
	 * @return void
	 */
	private function insert( array $fields ) {
		$this->ensure_table();

		global $wpdb;

		$fields               = $this->sanitize_insert_fields( $fields );
		$fields['created_at'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Audit log write; no WP API equivalent for a custom table.
		$result = $wpdb->insert( $this->table_name(), $fields );

		if ( false === $result ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional server-side logging when audit persistence fails.
			error_log(
				sprintf(
					'wpe-auth-core audit log: insert failed for event_type=%1$s (last_error=%2$s)',
					$fields['event_type'] ?? '',
					$wpdb->last_error ?? ''
				)
			);
			return;
		}

		$this->maybe_prune();
	}

	/**
	 * Truncate string columns to their VARCHAR widths before insert.
	 *
	 * @param array<string, mixed> $fields Row data.
	 *
	 * @return array<string, mixed>
	 */
	private function sanitize_insert_fields( array $fields ): array {
		if ( isset( $fields['event_type'] ) ) {
			$fields['event_type'] = $this->truncate_string( (string) $fields['event_type'], self::MAX_EVENT_TYPE_LENGTH );
		}

		if ( isset( $fields['route_type'] ) ) {
			$fields['route_type'] = $this->truncate_string( (string) $fields['route_type'], self::MAX_ROUTE_TYPE_LENGTH );
		}

		if ( isset( $fields['ability_name'] ) ) {
			$fields['ability_name'] = $this->truncate_string( (string) $fields['ability_name'], self::MAX_ABILITY_NAME_LENGTH );
		}

		if ( isset( $fields['wpe_user_subject'] ) ) {
			$fields['wpe_user_subject'] = $this->truncate_string( (string) $fields['wpe_user_subject'], self::MAX_WPE_USER_SUBJECT_LENGTH );
		}

		if ( isset( $fields['reason'] ) ) {
			$fields['reason'] = $this->truncate_string( (string) $fields['reason'], self::MAX_REASON_LENGTH );
		}

		return $fields;
	}

	/**
	 * Truncate a string to a maximum length, appending ellipsis if truncated.
	 *
	 * @param string $value      The string to truncate.
	 * @param int    $max_length Maximum allowed length.
	 *
	 * @return string Truncated string.
	 */
	private function truncate_string( string $value, int $max_length ): string {
		if ( mb_strlen( $value ) <= $max_length ) {
			return $value;
		}

		return mb_substr( $value, 0, $max_length - 3 ) . '...';
	}

	/**
	 * Opportunistically prune the oldest rows once the table exceeds
	 * MAX_ROWS, on a small fraction of inserts.
	 *
	 * @return void
	 */
	private function maybe_prune() {
		if ( 0 !== wp_rand( 0, 49 ) ) {
			return;
		}

		global $wpdb;

		$table_name = $this->table_name();

		$batches = 0;

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Opportunistic pruning to bound audit log table growth; no WP API equivalent.
			$deleted = $wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table_name} WHERE id NOT IN (SELECT id FROM (SELECT id FROM {$table_name} ORDER BY id DESC LIMIT %d) AS keep_ids) LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name is not user input; interpolated separately from the prepared values.
					self::MAX_ROWS,
					self::PRUNE_BATCH_SIZE
				)
			);
			++$batches;
		} while (
			false !== $deleted
			&& $deleted >= self::PRUNE_BATCH_SIZE
			&& $batches < self::MAX_PRUNE_BATCHES_PER_CALL
		);
	}
}
