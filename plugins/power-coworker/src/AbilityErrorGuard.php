<?php
/**
 * Converts ability execution failures into structured WP_Error results.
 *
 * An ability callback that throws used to surface to the agent as whatever the
 * REST layer made of it — in the worst case a PHP fatal rendered as an HTML
 * error page, handed to the model verbatim. This wraps every ability callback
 * so a Throwable becomes a WP_Error carrying one of the gateway's bounded
 * error codes, which the browser seam forwards as the tool_result's
 * `error_code`.
 *
 * Scope: PHP 7+ turns most "fatals" (calling a method on null, type errors,
 * bad argument counts) into a Throwable, so catching Throwable here covers
 * them. Genuinely uncatchable fatals — memory exhaustion, the execution-time
 * limit — never reach a catch block in any language runtime; those are caught
 * on the browser side, where a non-JSON response is classified as
 * wp_fatal_error rather than passed through as markup. The two layers together
 * are what make "fatals are converted, not passed through" true.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker;

defined( 'ABSPATH' ) || exit;

/**
 * Class AbilityErrorGuard
 *
 * Wraps ability execute callbacks so failures return structured errors.
 */
final class AbilityErrorGuard {

	/**
	 * Error code for an ability whose callback threw.
	 *
	 * Mirrors the gateway's `tools.ErrorCodeExecutionFailed`. The bounded set
	 * lives in services/ai-gateway/internal/tools/error.go, and the gateway
	 * rejects a tool_result carrying a code outside it — keep any code used
	 * here in step with that set.
	 *
	 * @since 0.5.0
	 * @var string
	 */
	public const CODE_EXECUTION_FAILED = 'execution_failed';

	/**
	 * Error code for a caught PHP Error (as opposed to a thrown Exception).
	 *
	 * Mirrors the gateway's `tools.ErrorCodeWPFatal`. A PHP Error is what an
	 * older PHP would have made a hard fatal, so it is reported as one rather
	 * than lumped in with an ordinary application exception — a rollup can
	 * then tell "this site has a broken plugin" apart from "this ability
	 * rejected the request".
	 *
	 * @since 0.5.0
	 * @var string
	 */
	public const CODE_WP_FATAL = 'wp_fatal_error';

	/**
	 * Maximum length of the class name reported to the caller.
	 *
	 * A class name is a PHP symbol, not user data, so this is a sanity bound
	 * against a pathological name rather than a privacy control.
	 *
	 * @since 0.5.0
	 * @var int
	 */
	private const MAX_CLASS_NAME_LENGTH = 120;

	/**
	 * Wrap an ability execute callback so a Throwable becomes a WP_Error.
	 *
	 * The wrapper is transparent on the success path: whatever the callback
	 * returns — including a WP_Error it produced deliberately — is passed
	 * through untouched.
	 *
	 * @since 0.5.0
	 *
	 * @param string   $ability_id Namespaced ability ID, used for logging only.
	 * @param callable $callback   The ability's execute_callback.
	 * @return callable A callback with the same signature that never throws.
	 */
	public static function wrap( string $ability_id, callable $callback ): callable {
		return static function ( ...$args ) use ( $ability_id, $callback ) {
			try {
				return $callback( ...$args );
			} catch ( \Throwable $throwable ) {
				return self::to_wp_error( $ability_id, $throwable );
			}
		};
	}

	/**
	 * Convert a caught Throwable into a structured WP_Error.
	 *
	 * @since 0.5.0
	 *
	 * @param string     $ability_id Namespaced ability ID.
	 * @param \Throwable $throwable  The caught throwable.
	 * @return \WP_Error The structured error.
	 */
	private static function to_wp_error( string $ability_id, \Throwable $throwable ): \WP_Error {
		$code = $throwable instanceof \Error ? self::CODE_WP_FATAL : self::CODE_EXECUTION_FAILED;

		// The full message, file and line are logged here and deliberately NOT
		// returned to the caller (see client_message). The two destinations are
		// different trust boundaries, which is why the same text is treated
		// differently on each.
		//
		// A tool result leaves the site: it is sent to a third-party model
		// provider and persisted in the gateway's session transcript, so PHP-30
		// applies to it in full. The error log stays on the site, under the
		// owner's control, and is already where PHP writes its own diagnostics.
		// Had this guard not caught the throwable, PHP would have logged the
		// identical message plus a full stack trace to that same destination —
		// so this line discloses strictly less than the uncaught behaviour it
		// replaces, to an audience that already has it.
		//
		// Redacting here as well would leave a failure with no diagnosable
		// record anywhere, which is worse for the site owner than not catching
		// the throwable at all.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- No logger is available inside an ability callback; this is the only record of a swallowed failure.
		error_log(
			sprintf(
				'Power Coworker: ability %1$s failed with %2$s at %3$s:%4$d — %5$s',
				$ability_id,
				get_class( $throwable ),
				$throwable->getFile(),
				$throwable->getLine(),
				$throwable->getMessage()
			)
		);

		return new \WP_Error(
			$code,
			self::client_message( $throwable ),
			array(
				'status'     => 500,
				'error_code' => $code,
				'ability'    => $ability_id,
			)
		);
	}

	/**
	 * Build the client-facing message for a caught Throwable.
	 *
	 * The throwable's own message is deliberately NOT forwarded. It is
	 * arbitrary text from whichever plugin threw, and on a site with a broad
	 * plugin ecosystem it routinely carries things that must not leave the
	 * site: a PDOException repeats the failing SQL, a filesystem error repeats
	 * an absolute path, an HTTP client error can repeat a URL with a token in
	 * the query string. A tool result travels to the model provider and is
	 * persisted in the session transcript, so PHP-30 applies — the reference
	 * to the full detail is the site's error log, written in to_wp_error().
	 *
	 * What the caller gets instead is the exception's class, which is a code
	 * symbol rather than data. Together with the bounded error code it is
	 * enough to tell a configuration failure from a crash, and enough for a
	 * site owner to find the matching log line.
	 *
	 * @since 0.5.0
	 *
	 * @param \Throwable $throwable The caught throwable.
	 * @return string The client-facing message.
	 */
	private static function client_message( \Throwable $throwable ): string {
		if ( $throwable instanceof \Error ) {
			return sprintf(
				/* translators: %s: PHP class name of the error, e.g. TypeError. */
				__( 'The site hit a PHP fatal error (%s) while running this ability, so it did not run. The full error is in the site error log.', 'power-coworker' ),
				self::safe_class_name( $throwable )
			);
		}

		return sprintf(
			/* translators: %s: PHP class name of the exception, e.g. RuntimeException. */
			__( 'The ability failed to execute (%s). The full error is in the site error log.', 'power-coworker' ),
			self::safe_class_name( $throwable )
		);
	}

	/**
	 * The throwable's class name, reduced to something safe to return.
	 *
	 * An anonymous class reports as `class@anonymous` followed by the defining
	 * file path and line — which would reintroduce exactly the path disclosure
	 * client_message() exists to avoid. Everything from the marker on is
	 * dropped for that case.
	 *
	 * @since 0.5.0
	 *
	 * @param \Throwable $throwable The caught throwable.
	 * @return string A class name safe to return to the caller.
	 */
	private static function safe_class_name( \Throwable $throwable ): string {
		$class = get_class( $throwable );

		$anonymous_at = strpos( $class, '@anonymous' );
		if ( false !== $anonymous_at ) {
			return 'class@anonymous';
		}

		if ( strlen( $class ) > self::MAX_CLASS_NAME_LENGTH ) {
			return substr( $class, 0, self::MAX_CLASS_NAME_LENGTH );
		}

		return $class;
	}
}
