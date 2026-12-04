<?php
/**
 * One-shot migrator used by the legacy `wpe-*` bootstrap bridges.
 *
 * Each legacy plugin ships a final in-place update that turns it into a thin
 * bridge: it loads this shared library and, on the next admin request by a
 * capable user, one-click installs its Power counterpart from PIS, then
 * deactivates itself. Connection state persists because auth lives in global
 * `wp_options`, not in the plugin folder.
 *
 * @package PowerBase
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

/**
 * Class Power_Base_Migrator
 */
class Power_Base_Migrator {

	/**
	 * Transient holding the post-migration admin notice payload.
	 *
	 * @var string
	 */
	const NOTICE_TRANSIENT = 'power_base_migration_notice';

	/**
	 * Legacy bundled-module token (substring) => Power extension slug.
	 *
	 * Used by the hub bridge to fan out to whichever extensions a
	 * previously-bundled site had enabled. Best-effort: matched as a
	 * case-insensitive substring against each stored module key.
	 *
	 * @var array<string, string>
	 */
	const MODULE_MAP = array(
		'connector' => 'power-connector',
		'coworker'  => 'power-coworker',
		'agent'     => 'power-coworker',
		'chatbot'   => 'power-chatbot',
	);

	/**
	 * Run the migration for a bridge plugin.
	 *
	 * Idempotent and capability-gated; safe to call on every admin_init.
	 *
	 * @param string $self_basename Bridge plugin basename (plugin_basename(__FILE__)).
	 * @param string $target_slug   Power plugin slug to install (e.g. 'power').
	 * @param bool   $is_hub        Whether this is the hub bridge (fan out to modules).
	 * @return void
	 */
	public static function migrate( string $self_basename, string $target_slug, bool $is_hub = false ): void {
		if ( ! is_admin() || ! current_user_can( 'install_plugins' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$slugs = array( $target_slug );
		if ( $is_hub ) {
			foreach ( self::enabled_extension_slugs() as $slug ) {
				if ( ! in_array( $slug, $slugs, true ) ) {
					$slugs[] = $slug;
				}
			}
		}

		$failed = array();
		foreach ( $slugs as $slug ) {
			$result = Power_Base_Installer::install_and_activate( $slug );
			if ( is_wp_error( $result ) ) {
				$failed[ $slug ] = $result->get_error_message();
			}
		}

		// Stand down only once the primary target is active; otherwise leave the
		// bridge in place so a later request (or a fixed filesystem) can retry.
		if ( ! self::is_slug_active( $target_slug ) ) {
			set_transient(
				self::NOTICE_TRANSIENT,
				array(
					'ok'     => false,
					'failed' => $failed,
				),
				HOUR_IN_SECONDS
			);
			return;
		}

		self::deactivate_self( $self_basename );
		set_transient(
			self::NOTICE_TRANSIENT,
			array(
				'ok'     => true,
				'failed' => $failed,
			),
			HOUR_IN_SECONDS
		);
	}

	/**
	 * Resolve Power extension slugs from a previously-bundled site's options.
	 *
	 * @return string[]
	 */
	public static function enabled_extension_slugs(): array {
		$modules = get_option( 'wpe_ai_enabled_modules', array() );
		if ( ! is_array( $modules ) ) {
			return array();
		}

		$slugs = array();
		foreach ( $modules as $key => $value ) {
			// Accept list-shaped module arrays and map-shaped entries with boolean flags.
			$token  = is_string( $key ) && ! is_int( $key ) ? $key : (string) $value;
			$token  = strtolower( $token );
			$active = is_int( $key ) ? true : (bool) $value;
			if ( ! $active ) {
				continue;
			}
			foreach ( self::MODULE_MAP as $needle => $slug ) {
				if ( false !== strpos( $token, $needle ) && ! in_array( $slug, $slugs, true ) ) {
					$slugs[] = $slug;
				}
			}
		}

		return $slugs;
	}

	/**
	 * Render and clear the post-migration admin notice.
	 *
	 * Hooked from Power_Base::init() so the newly-active Power hub shows it once
	 * after the bridge has stood down.
	 *
	 * @return void
	 */
	public static function render_notice(): void {
		$notice = get_transient( self::NOTICE_TRANSIENT );
		if ( ! is_array( $notice ) ) {
			return;
		}

		delete_transient( self::NOTICE_TRANSIENT );

		if ( ! empty( $notice['ok'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>'
				. esc_html__( 'You’re now running Power. The legacy plugin has been upgraded and deactivated.', 'power-base' )
				. '</p></div>';

			if ( ! empty( $notice['failed'] ) && is_array( $notice['failed'] ) ) {
				echo '<div class="notice notice-warning"><p>'
					. esc_html__( 'Some extensions could not be installed automatically:', 'power-base' )
					. '</p><ul>';
				foreach ( $notice['failed'] as $slug => $message ) {
					echo '<li><strong>' . esc_html( (string) $slug ) . ':</strong> '
						. esc_html( (string) $message ) . '</li>';
				}
				echo '</ul></div>';
			}

			return;
		}

		echo '<div class="notice notice-warning"><p>'
			. esc_html__( 'Power could not be installed automatically. Please install it from the WordPress Plugins screen, or contact support.', 'power-base' )
			. '</p></div>';
	}

	/**
	 * Whether a plugin slug is active (folder/<slug>.php).
	 *
	 * @param string $slug Plugin slug.
	 * @return bool
	 */
	private static function is_slug_active( string $slug ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active( Power_Base_Installer::basename_for_slug( $slug ) );
	}

	/**
	 * Deactivate the bridge plugin.
	 *
	 * @param string $self_basename Bridge plugin basename.
	 * @return void
	 */
	private static function deactivate_self( string $self_basename ): void {
		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		deactivate_plugins( $self_basename );
	}
}
