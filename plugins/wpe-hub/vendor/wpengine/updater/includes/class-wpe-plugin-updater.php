<?php
/**
 * Self-update mechanism backed by the WP Engine Product Info Service (PIS).
 *
 * Plugins declare an `Update URI` header pointing at their PIS endpoint
 * (host {@see WpePluginUpdater::PIS_HOST}). WordPress then fires the
 * `update_plugins_<host>` filter for every installed plugin with that host —
 * active or not — and this class answers it: fetch the PIS record, hand WP back
 * the version + package, and let core store the transient, render the update
 * UI, and perform the install. The "View details" modal is served via
 * `plugins_api`. No runtime registration is required; the header is the source
 * of truth, so coverage is independent of plugin load order or active state.
 *
 * @package WpePluginUpdater
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-wpe-plugin-updater-remote.php';

/**
 * Class WpePluginUpdater
 *
 * Constructed once via boot(); all remote responses are cached per slug to keep
 * PIS load low across a large install base.
 */
class WpePluginUpdater {

	/**
	 * Base URL of the Product Info Service plugins endpoint (slug appended).
	 *
	 * @var string
	 */
	const PIS_BASE_URL = 'https://wp-product-info.wpesvc.net/v1/plugins/';

	/**
	 * Host of the PIS endpoint. Must match the `Update URI` header host so
	 * WordPress dispatches the `update_plugins_<host>` filter to us.
	 *
	 * @var string
	 */
	const PIS_HOST = 'wp-product-info.wpesvc.net';

	/**
	 * Legacy Update URI path prefix still accepted when parsing slugs from
	 * installed plugin headers (canonical path is {@see PIS_BASE_URL}).
	 *
	 * @var string
	 */
	const LEGACY_UPDATE_URI_PATH = '/v1/wordpress/plugins/';

	/**
	 * Filter applied to the resolved PIS endpoint URL (override for local /
	 * staging testing or a custom mirror).
	 *
	 * @var string
	 */
	const ENDPOINT_FILTER = 'wpe_plugin_updater_endpoint';

	/**
	 * Transient key prefix for cached PIS responses (per slug).
	 *
	 * @var string
	 */
	const TRANSIENT_PREFIX = 'wpe_plugin_updater_info_';

	/**
	 * Hours to cache a successful PIS response.
	 *
	 * @var int
	 */
	const SUCCESS_TTL_HOURS = 12;

	/**
	 * Hours to cache a failed PIS fetch (negative cache).
	 *
	 * @var int
	 */
	const ERROR_TTL_HOURS = 1;

	/**
	 * Request timeout (seconds) for interactive admin requests.
	 *
	 * @var int
	 */
	const TIMEOUT_INTERACTIVE = 3;

	/**
	 * Request timeout (seconds) for background cron requests.
	 *
	 * @var int
	 */
	const TIMEOUT_CRON = 15;

	/**
	 * Successful HTTP status code.
	 *
	 * @var int
	 */
	const HTTP_OK = 200;

	/**
	 * Singleton instance.
	 *
	 * @var WpePluginUpdater|null
	 */
	private static $instance = null;

	/**
	 * Whether hooks have already been registered.
	 *
	 * @var bool
	 */
	private static $booted = false;

	/**
	 * Remote fetch and payload builder.
	 *
	 * @var WpePluginUpdaterRemote
	 */
	private WpePluginUpdaterRemote $remote;

	/**
	 * Boot the updater once: build the instance and register hooks.
	 *
	 * Idempotent so a double include (across bundled copies) is harmless.
	 *
	 * @return void
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		self::instance()->init_hooks();
	}

	/**
	 * Returns the singleton instance.
	 *
	 * @return WpePluginUpdater
	 */
	public static function instance(): WpePluginUpdater {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor enforces the singleton pattern.
	 */
	private function __construct() {
		$this->remote = new WpePluginUpdaterRemote();
	}

	/**
	 * Register WordPress hooks.
	 *
	 * `update_plugins_<host>` runs in any context (including cron) and for both
	 * active and inactive plugins; the error notice is admin-only.
	 *
	 * The force-check flush busts our per-slug PIS cache only when an admin
	 * clicks "Check again" on the Updates screen (`update-core.php?force-check=1`),
	 * so that explicit re-check fetches fresh from PIS. Routine checks keep using
	 * the cache (see SUCCESS_TTL_HOURS) — we deliberately do not flush on every
	 * scheduled `wp_update_plugins` run, which would defeat the cache. It runs at
	 * priority 9 so the flush precedes core's `wp_update_plugins()` (priority 10
	 * on the same hook).
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		foreach ( self::pis_hosts() as $host ) {
			add_filter( 'update_plugins_' . $host, array( $this, 'check_update' ), 10, 2 );
		}
		add_filter( 'plugins_api', array( $this, 'plugin_details' ), 10, 3 );

		if ( is_admin() ) {
			add_action( 'admin_notices', array( $this, 'maybe_render_error_notice' ) );
		}

		// Registered unconditionally: the action only fires on update-core.php (admin),
		// and boot timing must not skip it when is_admin() was false at plugins_loaded.
		add_action( 'load-update-core.php', array( $this, 'flush_cache_on_force_check' ), 9 );
	}

	/**
	 * Answer WordPress's per-plugin update query for our Update URI host.
	 *
	 * WordPress derives `new_version`, sets `id`/`plugin`, and routes the result
	 * to response vs no_update itself, so we only return the version + package.
	 *
	 * @param mixed                $update      Update payload from a prior filter (false by default).
	 * @param array<string, mixed> $plugin_data Plugin header data (includes UpdateURI and Version).
	 * @return mixed Update array for WordPress, or $update unchanged to pass through.
	 */
	public function check_update( $update, array $plugin_data ) {
		if ( empty( $plugin_data['UpdateURI'] ) ) {
			return $update;
		}

		$slug = $this->slug_from_update_uri( (string) $plugin_data['UpdateURI'] );
		if ( '' === $slug ) {
			return $update;
		}

		$installed = isset( $plugin_data['Version'] ) ? (string) $plugin_data['Version'] : '0';

		$info = $this->remote->fetch_info( $slug, $installed );
		if ( null === $info ) {
			return $update;
		}

		$package = $this->remote->package_url( $slug, $info );

		// Never advertise an uninstallable newer release (PIS gave a version but
		// no package URL) — WordPress would offer "Update now" then fail.
		if ( '' === $package && version_compare( (string) $info->version, $installed, '>' ) ) {
			return $update;
		}

		return $this->remote->build_update( $slug, $info, $package );
	}

	/**
	 * Provide the "View details" modal data for one of our plugins.
	 *
	 * @param mixed  $result The plugins_api result (false by default).
	 * @param string $action The requested plugins_api action.
	 * @param object $args   Request arguments (expects ->slug).
	 * @return mixed The details object for one of our slugs, else $result.
	 */
	public function plugin_details( $result, string $action, object $args ) {
		if ( 'plugin_information' !== $action || ! isset( $args->slug ) ) {
			return $result;
		}

		$slug  = (string) $args->slug;
		$slugs = $this->our_slugs();
		if ( ! isset( $slugs[ $slug ] ) ) {
			return $result;
		}

		$info = $this->remote->fetch_info( $slug, $slugs[ $slug ] );
		if ( null === $info ) {
			return $result;
		}

		return $this->remote->build_details_object( $slug, $info );
	}

	/**
	 * Render an admin notice when a recent PIS check failed.
	 *
	 * Limited to the Plugins and Updates screens so admins understand why an
	 * update is not appearing without noise elsewhere.
	 *
	 * @return void
	 */
	public function maybe_render_error_notice(): void {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || ! in_array( $screen->id, array( 'plugins', 'update-core' ), true ) ) {
			return;
		}

		foreach ( array_keys( $this->our_slugs() ) as $slug ) {
			$cached = get_transient( self::TRANSIENT_PREFIX . $slug );
			// A string in the cache is the negative-cache error code; it expires
			// with the short error TTL, so the notice self-clears.
			if ( is_string( $cached ) && '' !== $cached ) {
				$this->render_notice( $slug, $cached );
			}
		}
	}

	/**
	 * Clear cached update state for a slug. Call from a plugin's uninstall.php.
	 *
	 * @param string $slug Plugin slug.
	 * @return void
	 */
	public static function clear( string $slug ): void {
		delete_transient( self::TRANSIENT_PREFIX . $slug );
	}

	/**
	 * Resolve the active PIS plugins base URL for this install.
	 *
	 * Staging CI builds inject {@see POWER_UPDATE_SOURCE} with the full plugins
	 * endpoint base URL; production builds use {@see PIS_BASE_URL}.
	 *
	 * @return string
	 */
	public static function pis_base_url(): string {
		if ( defined( 'POWER_UPDATE_SOURCE' ) && '' !== POWER_UPDATE_SOURCE ) {
			return trailingslashit( POWER_UPDATE_SOURCE );
		}

		return self::PIS_BASE_URL;
	}

	/**
	 * PIS hosts this install may use for update checks and package downloads.
	 *
	 * @return string[]
	 */
	public static function pis_hosts(): array {
		$hosts = array( self::PIS_HOST );

		if ( defined( 'POWER_UPDATE_SOURCE' ) && '' !== POWER_UPDATE_SOURCE ) {
			$host = wp_parse_url( POWER_UPDATE_SOURCE, PHP_URL_HOST );
			if ( is_string( $host ) && '' !== $host && ! in_array( $host, $hosts, true ) ) {
				$hosts[] = $host;
			}
		}

		return $hosts;
	}

	/**
	 * Installed plugins managed by this updater (slug => version).
	 *
	 * @return array<string, string>
	 */
	public static function managed_slugs(): array {
		return self::instance()->our_slugs();
	}

	/**
	 * Snapshot of the cached PIS response for one slug.
	 *
	 * @param string $slug Plugin slug.
	 * @return array{state: string, pis_version: string, error_code: string, expires_at: string}
	 */
	public static function get_cache_snapshot( string $slug ): array {
		$key    = self::TRANSIENT_PREFIX . $slug;
		$cached = get_transient( $key );

		$snapshot = array(
			'state'       => 'miss',
			'pis_version' => '',
			'error_code'  => '',
			'expires_at'  => '',
		);

		if ( is_object( $cached ) ) {
			$snapshot['state']       = 'hit';
			$snapshot['pis_version'] = isset( $cached->version ) ? (string) $cached->version : '';
		} elseif ( is_string( $cached ) && '' !== $cached ) {
			$snapshot['state']      = 'error';
			$snapshot['error_code'] = $cached;
		}

		$expires = get_option( '_transient_timeout_' . $key );
		if ( is_numeric( $expires ) && (int) $expires > 0 ) {
			$snapshot['expires_at'] = gmdate( 'Y-m-d H:i:s', (int) $expires ) . ' GMT';
		}

		return $snapshot;
	}

	/**
	 * Flush every cached PIS response so the next check fetches fresh from PIS.
	 *
	 * Used by the manual "Check again" path (see flush_cache_on_force_check())
	 * to bypass the cache on demand. Clearing also drops any negative cache,
	 * letting a previously failed check retry immediately. Only our own slugs
	 * are touched.
	 *
	 * @return void
	 */
	public function flush_cache(): void {
		foreach ( array_keys( $this->our_slugs() ) as $slug ) {
			self::clear( $slug );
		}
	}

	/**
	 * Flush the PIS cache when an admin requests a manual update re-check.
	 *
	 * The "Check again" control on the Updates screen links to
	 * `update-core.php?force-check=1`. Without this, our cached PIS response would be
	 * served and a force-check would appear to do nothing for WP Engine plugins.
	 *
	 * Only our per-slug PIS transients are cleared — WordPress core's own
	 * `update_plugins` site transient is left untouched.
	 *
	 * @return void
	 */
	public function flush_cache_on_force_check(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check of WordPress's own force-check flag; the only effect is deleting our own transient (read-only, idempotent) and the screen is capability-gated.
		if ( empty( $_GET['force-check'] ) ) {
			return;
		}

		$this->flush_cache();
	}

	/**
	 * Map of our plugins (slug => installed version), derived from installed
	 * plugins whose Update URI host matches PIS_HOST. Independent of active
	 * state.
	 *
	 * @return array<string, string>
	 */
	private function our_slugs(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$slugs = array();
		foreach ( get_plugins() as $plugin_data ) {
			$uri = isset( $plugin_data['UpdateURI'] ) ? (string) $plugin_data['UpdateURI'] : '';
			if ( '' === $uri ) {
				continue;
			}

			$host = wp_parse_url( $uri, PHP_URL_HOST );
			if ( ! is_string( $host ) || ! in_array( $host, self::pis_hosts(), true ) ) {
				continue;
			}

			$slug = $this->slug_from_update_uri( $uri );
			if ( '' !== $slug ) {
				$slugs[ $slug ] = isset( $plugin_data['Version'] ) ? (string) $plugin_data['Version'] : '';
			}
		}

		return $slugs;
	}

	/**
	 * Extract the plugin slug from a PIS Update URI.
	 *
	 * Accepts the canonical path `/v1/plugins/<slug>` and the legacy
	 * `/v1/wordpress/plugins/<slug>` shape. Anything else resolves to '' so we
	 * never act on an unexpected URI.
	 *
	 * @param string $uri Update URI.
	 * @return string Single-segment slug, or '' when the path does not match.
	 */
	private function slug_from_update_uri( string $uri ): string {
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( '' === $path ) {
			return '';
		}

		$bases = array(
			(string) wp_parse_url( self::PIS_BASE_URL, PHP_URL_PATH ),
			(string) wp_parse_url( self::pis_base_url(), PHP_URL_PATH ),
			self::LEGACY_UPDATE_URI_PATH,
		);
		$bases = array_values( array_unique( array_filter( $bases ) ) );

		foreach ( $bases as $base ) {
			if ( 0 !== strpos( $path, $base ) ) {
				continue;
			}

			$slug = trim( substr( $path, strlen( $base ) ), '/' );

			// The remainder must be exactly one path segment.
			if ( '' !== $slug && false === strpos( $slug, '/' ) ) {
				return $slug;
			}
		}

		return '';
	}

	/**
	 * Validate a package URL host against the allowlist.
	 *
	 * @param string $url Package URL.
	 * @return bool
	 */
	public static function is_allowed_package_url( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}

		return in_array( $host, self::pis_hosts(), true );
	}

	/**
	 * Render a single error notice.
	 *
	 * @param string $slug Plugin slug.
	 * @param string $code Error code.
	 * @return void
	 */
	private function render_notice( string $slug, string $code ): void {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: plugin slug, 2: human-readable error reason. */
					__( 'WP Engine could not check for updates to %1$s: %2$s', 'wpe-plugin-updater' ),
					$slug,
					$this->error_text( $code )
				)
			)
		);
	}

	/**
	 * Map a PIS error code to human-readable notice text.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private function error_text( string $code ): string {
		switch ( $code ) {
			case 'key-unknown':
				return __( 'the product is unknown to the update service.', 'wpe-plugin-updater' );
			case 'invalid_response':
				return __( 'the update service returned an unexpected response.', 'wpe-plugin-updater' );
			default:
				return __( 'the update service was unreachable. This may be temporary.', 'wpe-plugin-updater' );
		}
	}
}
