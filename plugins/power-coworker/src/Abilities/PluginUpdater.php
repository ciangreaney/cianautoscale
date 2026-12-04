<?php
/**
 * Runs a single plugin upgrade and reports exactly what happened.
 *
 * Split out of {@see Plugins} because the upgrade is the one part of the plugin
 * abilities that mutates the filesystem, can fail part-way, and has to be able
 * to describe a partial outcome. It drives core's `Plugin_Upgrader::bulk_upgrade()`
 * with the automatic (non-echoing) skin — the same path core's AJAX plugin
 * updater uses — so an active (including network-active) plugin is never
 * deactivated while its files are replaced. The installed version and active
 * state are read back from WordPress afterwards rather than what it hoped
 * would happen.
 *
 * The caller ({@see Plugins::update_plugin()}) owns the capability and
 * file-modification checks; this class assumes both have passed.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class PluginUpdater
 *
 * Upgrades one installed plugin and describes the outcome.
 */
class PluginUpdater {

	/**
	 * How many upgrader progress messages are echoed back to the caller. The
	 * upgrader is chatty and its output is diagnostic only, so the tail is
	 * dropped rather than spent on model context.
	 *
	 * @var int
	 */
	const MAX_DETAILS = 20;

	/**
	 * WordPress filesystem method that writes plugin files without prompting
	 * for FTP/SSH credentials. Any other method cannot be completed from an
	 * agent conversation.
	 *
	 * @var string
	 */
	const FILESYSTEM_DIRECT = 'direct';

	/**
	 * Placeholder substituted for any URL in an upgrader progress message.
	 * Package URLs for premium plugins commonly carry a signed token.
	 *
	 * @var string
	 */
	const URL_REDACTED = '[url removed]';

	/**
	 * Sentinel from {@see bulk_result()} when core's `bulk_upgrade()` returned
	 * the literal `true` for this plugin — meaning it was already current.
	 *
	 * @var string
	 */
	const BULK_ALREADY_CURRENT = 'already_up_to_date';

	/**
	 * Read access to the installed plugin set.
	 *
	 * @var InstalledPlugins
	 */
	private InstalledPlugins $installed;

	/**
	 * Constructor.
	 *
	 * @since 0.6.0
	 */
	public function __construct() {
		$this->installed = new InstalledPlugins();
	}

	/**
	 * Update one installed plugin to its latest available version.
	 *
	 * @since 0.6.0
	 *
	 * @param string $plugin_file Plugin file, e.g. `akismet/akismet.php`.
	 * @return array<string, mixed>|\WP_Error Update outcome, or WP_Error when the upgrade failed.
	 */
	public function update( string $plugin_file ) {
		$this->require_upgrader();

		$name               = $this->plugin_name( $plugin_file );
		$before             = $this->installed_version( $plugin_file );
		$was_active         = \is_plugin_active( $plugin_file );
		$was_network_active = \is_plugin_active_for_network( $plugin_file );

		// Answer "is there anything to do?" before "can we do it?": a plugin that
		// is already current needs no filesystem access, so a host without direct
		// access should still hear "already up to date" rather than an error.
		if ( ! $this->has_update( $plugin_file ) ) {
			// The cached update data may simply be stale, so ask WordPress to
			// refresh once (it applies its own check interval) before concluding
			// that the plugin is current.
			wp_update_plugins();

			if ( ! $this->has_update( $plugin_file ) ) {
				return $this->up_to_date_result( $plugin_file, $name, $before, $was_active );
			}
		}

		if ( ! $this->can_write_plugin_files() ) {
			return $this->filesystem_unavailable( $plugin_file, $name );
		}

		return $this->run_upgrade( $plugin_file, $name, $before, $was_active, $was_network_active );
	}

	/**
	 * Run the upgrader and describe the outcome.
	 *
	 * Uses `bulk_upgrade()` (core's AJAX updater path) so an active plugin is
	 * never deactivated while its files are replaced. `upgrade()` would
	 * silently deactivate — including network-wide — and require a restore
	 * that re-runs activation hooks.
	 *
	 * @param string $plugin_file         Plugin file.
	 * @param string $name                Plugin display name.
	 * @param string $before              Version installed before the upgrade.
	 * @param bool   $was_active          Whether the plugin was active.
	 * @param bool   $was_network_active  Whether the plugin was network-active.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function run_upgrade( string $plugin_file, string $name, string $before, bool $was_active, bool $was_network_active ) {
		$skin     = new \Automatic_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$results  = $upgrader->bulk_upgrade( array( $plugin_file ) );
		$details  = $this->details( $skin->get_upgrade_messages() );
		$result   = $this->bulk_result( $results, $plugin_file );

		if ( self::BULK_ALREADY_CURRENT === $result ) {
			return $this->up_to_date_result( $plugin_file, $name, $before, $was_active );
		}

		if ( true !== $result ) {
			return $this->failure( $plugin_file, $name, $before, $result, $details );
		}

		return $this->success( $plugin_file, $name, $before, $was_active, $was_network_active, $details );
	}

	/**
	 * Outcome for a plugin that has no update available.
	 *
	 * @param string $plugin_file Plugin file.
	 * @param string $name        Plugin display name.
	 * @param string $version     Installed version.
	 * @param bool   $active      Whether the plugin is active.
	 * @return array<string, mixed>
	 */
	private function up_to_date_result( string $plugin_file, string $name, string $version, bool $active ): array {
		return array(
			'success'          => true,
			'status'           => 'already_up_to_date',
			'plugin_file'      => $plugin_file,
			'name'             => $name,
			'previous_version' => $version,
			'version'          => $version,
			'changed'          => false,
			'active'           => $active,
			'reactivated'      => false,
			'warnings'         => array(),
			'details'          => array(),
			'message'          => sprintf(
				/* translators: 1: plugin name, 2: installed version */
				__( '%1$s is already at version %2$s — no update is available, so nothing was changed.', 'power-coworker' ),
				$name,
				$version
			),
		);
	}

	/**
	 * Outcome for a completed upgrade.
	 *
	 * `bulk_upgrade()` leaves an active plugin active. Restore is belt-and-braces
	 * for anything that still switched it off, and the result says whether that
	 * ran.
	 *
	 * @param string   $plugin_file         Plugin file.
	 * @param string   $name                Plugin display name.
	 * @param string   $before              Version installed before the upgrade.
	 * @param bool     $was_active          Whether the plugin was active before the upgrade.
	 * @param bool     $was_network_active  Whether the plugin was network-active.
	 * @param string[] $details             Upgrader progress messages.
	 * @return array<string, mixed>
	 */
	private function success( string $plugin_file, string $name, string $before, bool $was_active, bool $was_network_active, array $details ): array {
		// Plugin_Upgrader clears the plugin cache on its way out, so this reads
		// the newly installed headers rather than the stale ones.
		$after    = $this->installed_version( $plugin_file );
		$warnings = array();

		$reactivated = $this->restore_active_state( $plugin_file, $name, $was_active, $was_network_active, $warnings );

		if ( '' !== $before && $after === $before ) {
			$warnings[] = sprintf(
				/* translators: 1: plugin name, 2: installed version */
				__( 'WordPress reported the update to %1$s as complete, but the installed version is still %2$s. Check the plugin in wp-admin before relying on it.', 'power-coworker' ),
				$name,
				$after
			);
		}

		return array(
			'success'          => true,
			'status'           => 'updated',
			'plugin_file'      => $plugin_file,
			'name'             => $name,
			'previous_version' => $before,
			'version'          => $after,
			'changed'          => true,
			'active'           => \is_plugin_active( $plugin_file ),
			'reactivated'      => $reactivated,
			'warnings'         => $warnings,
			'details'          => $details,
			'message'          => sprintf(
				/* translators: 1: plugin name, 2: previous version, 3: installed version */
				__( '%1$s was updated from version %2$s to %3$s.', 'power-coworker' ),
				$name,
				$before,
				$after
			),
		);
	}

	/**
	 * Switch a plugin back on when the upgrade turned it off.
	 *
	 * Uses a silent, network-aware activate so a network-active plugin is not
	 * demoted to the current site and activation hooks do not re-run.
	 *
	 * @param string   $plugin_file         Plugin file.
	 * @param string   $name                Plugin display name.
	 * @param bool     $was_active          Whether the plugin was active before the upgrade.
	 * @param bool     $was_network_active  Whether the plugin was network-active.
	 * @param string[] $warnings            Warning list, appended to by reference.
	 * @return bool Whether the plugin was switched back on by this call.
	 */
	private function restore_active_state( string $plugin_file, string $name, bool $was_active, bool $was_network_active, array &$warnings ): bool {
		if ( ! $was_active || \is_plugin_active( $plugin_file ) ) {
			return false;
		}

		$activated = \activate_plugin( $plugin_file, '', $was_network_active, true );
		$is_active = $this->plugin_is_active( $plugin_file );

		// activate_plugin() can return unexpected_output after it has already
		// added the plugin to the active list. Trust the post-call state.
		if ( $is_active ) {
			if ( is_wp_error( $activated ) ) {
				$warnings[] = sprintf(
					/* translators: 1: plugin name, 2: reason reported by WordPress */
					__( '%1$s is active again, but WordPress reported: %2$s', 'power-coworker' ),
					$name,
					$activated->get_error_message()
				);
			}

			return true;
		}

		$reason = is_wp_error( $activated )
			? $activated->get_error_message()
			: __( 'WordPress did not report a reason.', 'power-coworker' );

		$warnings[] = sprintf(
			/* translators: 1: plugin name, 2: reason reported by WordPress */
			__( '%1$s was updated but could not be switched back on and is now inactive: %2$s', 'power-coworker' ),
			$name,
			$reason
		);

		return false;
	}

	/**
	 * Error for an upgrade that did not replace the plugin's files.
	 *
	 * @param string                     $plugin_file Plugin file.
	 * @param string                     $name        Plugin display name.
	 * @param string                     $version     Installed version.
	 * @param \WP_Error|bool|string|null $result      Failure value from bulk_upgrade(), or false.
	 * @param string[]                   $details     Upgrader progress messages.
	 * @return \WP_Error
	 */
	private function failure( string $plugin_file, string $name, string $version, $result, array $details ): \WP_Error {
		$reason = is_wp_error( $result )
			? $result->get_error_message()
			: __( 'WordPress did not report a reason.', 'power-coworker' );

		return new \WP_Error(
			'plugin_update_failed',
			sprintf(
				/* translators: 1: plugin name, 2: installed version, 3: reason reported by WordPress */
				__( '%1$s was not updated and is still at version %2$s: %3$s', 'power-coworker' ),
				$name,
				$version,
				$reason
			),
			array(
				'plugin_file' => $plugin_file,
				'version'     => $version,
				'active'      => \is_plugin_active( $plugin_file ),
				'details'     => $details,
			)
		);
	}

	/**
	 * Whether WordPress currently offers an update for a plugin.
	 *
	 * @phpstan-impure Re-reads the update_plugins site transient, which wp_update_plugins() rewrites.
	 *
	 * @param string $plugin_file Plugin file.
	 * @return bool
	 */
	private function has_update( string $plugin_file ): bool {
		$transient = get_site_transient( 'update_plugins' );
		$stored    = is_object( $transient ) ? get_object_vars( $transient ) : array();

		if ( ! isset( $stored['response'] ) || ! is_array( $stored['response'] ) ) {
			return false;
		}

		return isset( $stored['response'][ $plugin_file ] );
	}

	/**
	 * The installed version of a plugin, or '' when it cannot be read.
	 *
	 * Read back from WordPress after the upgrade, so it reports what is on disk
	 * rather than what the upgrader intended to put there.
	 *
	 * @phpstan-impure Re-reads live state, which the upgrade mutates.
	 *
	 * @param string $plugin_file Plugin file.
	 * @return string
	 */
	private function installed_version( string $plugin_file ): string {
		return $this->installed->version( $plugin_file );
	}

	/**
	 * The display name of a plugin, falling back to its file.
	 *
	 * @param string $plugin_file Plugin file.
	 * @return string
	 */
	private function plugin_name( string $plugin_file ): string {
		return $this->installed->name( $plugin_file );
	}

	/**
	 * Whether a plugin is currently active (site or network).
	 *
	 * @phpstan-impure Re-reads live state, which activate_plugin() mutates.
	 *
	 * @param string $plugin_file Plugin file.
	 * @return bool
	 */
	private function plugin_is_active( string $plugin_file ): bool {
		return \is_plugin_active( $plugin_file );
	}

	/**
	 * Bounded, tag-free, URL-free copy of the upgrader's progress messages.
	 *
	 * The skin's messages carry markup and the package download URL. A tool
	 * result must never hand raw HTML or a signed/tokenized URL back to a
	 * model, so both are stripped before the messages leave here.
	 *
	 * @param array<int, mixed> $messages Raw upgrader messages.
	 * @return string[]
	 */
	private function details( array $messages ): array {
		$details = array();

		foreach ( array_slice( $messages, 0, self::MAX_DETAILS ) as $message ) {
			if ( ! is_scalar( $message ) ) {
				continue;
			}

			$text = $this->redact_urls( trim( wp_strip_all_tags( (string) $message ) ) );
			if ( '' !== $text ) {
				$details[] = $text;
			}
		}

		return $details;
	}

	/**
	 * Replace http(s) URLs so a premium package token never reaches the model.
	 *
	 * @param string $text Tag-stripped upgrader message.
	 * @return string
	 */
	private function redact_urls( string $text ): string {
		$redacted = preg_replace( '#https?://\S+#i', self::URL_REDACTED, $text );

		return is_string( $redacted ) ? trim( $redacted ) : $text;
	}

	/**
	 * Load the wp-admin upgrader and plugin APIs.
	 *
	 * All four files live in wp-admin and are absent on front-end and REST
	 * requests; class-wp-upgrader.php additionally depends on file.php and
	 * misc.php being loaded first.
	 *
	 * @return void
	 */
	private function require_upgrader(): void {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! class_exists( '\Plugin_Upgrader' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/misc.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}
	}

	/**
	 * Whether WordPress can write plugin files without prompting for credentials.
	 *
	 * FTP/SSH filesystem methods would otherwise collect credentials via an HTML
	 * form that cannot be completed from an agent conversation.
	 *
	 * @return bool
	 */
	private function can_write_plugin_files(): bool {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$context = defined( 'WP_PLUGIN_DIR' ) ? WP_PLUGIN_DIR : '';

		return self::FILESYSTEM_DIRECT === get_filesystem_method( array(), $context );
	}

	/**
	 * Error when the site's filesystem cannot be written from this request.
	 *
	 * @param string $plugin_file Plugin file.
	 * @param string $name        Plugin display name.
	 * @return \WP_Error
	 */
	private function filesystem_unavailable( string $plugin_file, string $name ): \WP_Error {
		return new \WP_Error(
			'plugin_filesystem_unavailable',
			sprintf(
				/* translators: %s: plugin name */
				__( 'This site cannot update plugins from here because WordPress does not have direct filesystem access. Update %s from wp-admin, where filesystem credentials can be entered if needed.', 'power-coworker' ),
				$name
			),
			array( 'plugin_file' => $plugin_file )
		);
	}

	/**
	 * Normalise `bulk_upgrade()`'s return to true on a file replacement, the
	 * already-current sentinel, or the failure.
	 *
	 * `bulk_upgrade()` returns false when the filesystem cannot be connected, or
	 * an array keyed by plugin file. Per-plugin values are: the result array of
	 * `WP_Upgrader::run()` on a successful replacement, the literal `true` when
	 * the update transient no longer lists this plugin (already current), or
	 * WP_Error / false on failure.
	 *
	 * @param array<string, mixed>|false $results     Return value of bulk_upgrade().
	 * @param string                     $plugin_file Plugin file that was upgraded.
	 * @return true|string|\WP_Error|false
	 */
	private function bulk_result( $results, string $plugin_file ) {
		if ( ! is_array( $results ) || ! isset( $results[ $plugin_file ] ) ) {
			return false;
		}

		$result = $results[ $plugin_file ];
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( true === $result ) {
			return self::BULK_ALREADY_CURRENT;
		}

		if ( ! is_array( $result ) ) {
			return false;
		}

		return true;
	}
}
