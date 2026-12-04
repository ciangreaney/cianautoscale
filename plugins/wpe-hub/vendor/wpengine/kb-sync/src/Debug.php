<?php
/**
 * Opt-in diagnostic logger for the Knowledge Base sync.
 *
 * Disabled by default and completely inert unless the WPE_KB_SYNC_DEBUG
 * constant is defined and truthy (typically in wp-config.php on a dev or
 * staging site), so it is safe to ship. When enabled it traces the sync engine,
 * cron continuation, and collection resolution to the PHP error log.
 *
 * Every line is tagged with a per-request correlation id and the request origin
 * (cron / rest / admin / web), so the sequence of events across separate PHP
 * requests — e.g. a browser poll racing a WP-Cron batch — can be reconstructed
 * from the log. Reach for this when diagnosing stuck, looping, or stalled syncs.
 *
 * @package WPE\AI\KnowledgeBase\Sync
 */

declare( strict_types = 1 );

namespace WPE\AI\KnowledgeBase\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal, self-contained debug logger.
 *
 * @since 0.1.0
 */
class Debug {

	/**
	 * Per-request correlation id, computed once and reused for every line.
	 *
	 * @var string
	 */
	private static $request_id = '';

	/**
	 * Whether debug logging is enabled for this site.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return defined( 'WPE_KB_SYNC_DEBUG' ) && WPE_KB_SYNC_DEBUG;
	}

	/**
	 * Emit a structured debug line when enabled.
	 *
	 * @param string               $event   Short dotted event name (e.g. "engine.begin").
	 * @param array<string, mixed> $context Extra key/value context for this event.
	 *
	 * @return void
	 */
	public static function log( string $event, array $context = array() ): void {
		if ( ! self::enabled() ) {
			return;
		}

		$line = sprintf(
			'[kb-sync %s %s] %s %s',
			self::request_id(),
			self::origin(),
			$event,
			(string) wp_json_encode( $context )
		);

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Opt-in diagnostic logging, gated on WPE_KB_SYNC_DEBUG.
		error_log( $line );
	}

	/**
	 * A short id that is stable for the lifetime of the current PHP request.
	 *
	 * @return string
	 */
	private static function request_id(): string {
		if ( '' === self::$request_id ) {
			// A throwaway token to group this request's log lines; not
			// security-sensitive, just needs to be distinct per request.
			self::$request_id = str_pad( dechex( wp_rand( 0, 0xFFFFFF ) ), 6, '0', STR_PAD_LEFT );
		}

		return self::$request_id;
	}

	/**
	 * Classify the current request so cron and web/rest activity are distinguishable.
	 *
	 * @return string
	 */
	private static function origin(): string {
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return 'cron';
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}

		if ( function_exists( 'is_admin' ) && is_admin() ) {
			return 'admin';
		}

		return 'web';
	}
}
