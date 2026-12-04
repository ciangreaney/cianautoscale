<?php
/**
 * Debug panel for WP Engine Hub.
 *
 * Renders the admin bar debug button, debug modal, and all debug
 * information sections (registration, keypair, tokens, services).
 *
 * @package WPE\AI\Power
 */

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Class DebugPanel
 *
 * Provides admin-bar integration and a modal overlay that displays
 * detailed registration, token, keypair, and service configuration
 * data for debugging purposes.
 */
class DebugPanel {

	/**
	 * The capability required to view debug information.
	 *
	 * @var string
	 */
	const REQUIRED_CAPABILITY = 'manage_options';

	/**
	 * Default display text for absent/unset debug values.
	 *
	 * @var string
	 */
	const DEBUG_NOT_SET = 'Not set';

	/**
	 * Action name (admin-post.php) for saving the active environment.
	 *
	 * @var string
	 */
	const SAVE_ACTIVE_ENVIRONMENT_ACTION = 'wpe_hub_active_environment_save';

	/**
	 * Seconds the stranded-registration notice survives the redirect.
	 *
	 * Matches the auth library's own admin notices; long enough to outlive the
	 * redirect that follows, short enough not to reappear on a later page load.
	 *
	 * @var int
	 */
	const STRANDED_NOTICE_TTL = 60;

	/**
	 * Whether the WPE_HUB_DEBUG flag is enabled for this site.
	 *
	 * @return bool
	 */
	public static function is_debug_flag_enabled(): bool {
		return defined( 'WPE_HUB_DEBUG' ) && WPE_HUB_DEBUG;
	}

	/**
	 * Whether the current request may access the debug surfaces.
	 *
	 * Shared gate: the WPE_HUB_DEBUG flag plus the required capability.
	 *
	 * @return bool
	 */
	private static function debug_access_allowed(): bool {
		return self::is_debug_flag_enabled() && current_user_can( self::REQUIRED_CAPABILITY );
	}

	/**
	 * Whether the Coworker debug-health bundle is built and available.
	 *
	 * @return bool
	 */
	private static function coworker_debug_available(): bool {
		return defined( 'POWER_COWORKER_PLUGIN_DIR' )
			&& is_readable( POWER_COWORKER_PLUGIN_DIR . 'build/debug-health.asset.php' );
	}

	/**
	 * Add a debug button to the WordPress admin bar.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar The admin bar instance.
	 *
	 * @return void
	 */
	public function add_debug_admin_bar_button( $wp_admin_bar ) {
		if ( ! self::debug_access_allowed() ) {
			return;
		}

		$on_page = false;
		if ( is_admin() && function_exists( 'get_current_screen' ) ) {
			$screen  = get_current_screen();
			$on_page = null !== $screen && 'toplevel_page_' . Settings::MENU_SLUG === $screen->id;
		}

		$href = $on_page ? '#' : admin_url( 'admin.php?page=' . Settings::MENU_SLUG );

		$wp_admin_bar->add_node(
			array(
				'id'    => 'power-debug',
				'title' => __( 'Power Debug', 'power' ),
				'href'  => $href,
				'meta'  => array(
					'class' => 'power-debug-bar-item',
				),
			)
		);
	}

	/**
	 * Enqueue the debug modal script on the Hub settings page.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_debug_modal_assets( string $hook_suffix ) {
		if ( ! self::debug_access_allowed() ) {
			return;
		}

		if ( 'toplevel_page_' . Settings::MENU_SLUG !== $hook_suffix ) {
			return;
		}

		// The Overview page is an iwds React app; legacy wpe-notice styles are not
		// baked design system. The debug modal is still server-rendered (in
		// admin_footer) using design-system + power-admin markup, so it enqueues
		// the baked stylesheets it needs itself — only in debug mode.
		wp_enqueue_style(
			'wpe-design-system',
			POWER_HUB_PLUGIN_URL . 'admin/css/wpe-design-system.css',
			array(),
			POWER_HUB_VERSION
		);
		wp_enqueue_style(
			'power-admin',
			POWER_HUB_PLUGIN_URL . 'admin/css/power-admin.css',
			array( 'wpe-design-system' ),
			POWER_HUB_VERSION
		);

		wp_enqueue_script(
			'power-debug-modal',
			POWER_HUB_PLUGIN_URL . 'admin/js/power-debug-modal.js',
			array(),
			POWER_HUB_VERSION,
			true
		);

		self::enqueue_debug_knowledge_base_assets();
		self::enqueue_coworker_debug_assets();
	}

	/**
	 * Enqueue the knowledge-base debug bundle when its build manifest exists.
	 *
	 * @return void
	 */
	private static function enqueue_debug_knowledge_base_assets(): void {
		$kb_asset_file = POWER_HUB_PLUGIN_DIR . 'admin/build/debug-knowledge-base.asset.php';
		if ( ! is_readable( $kb_asset_file ) ) {
			return;
		}

		$kb_asset = include $kb_asset_file; // NOSONAR -- wp-scripts manifest return value is required.
		if ( ! is_array( $kb_asset ) ) {
			return;
		}

		$kb_dependencies = isset( $kb_asset['dependencies'] ) && is_array( $kb_asset['dependencies'] ) ? $kb_asset['dependencies'] : array();
		$kb_version      = isset( $kb_asset['version'] ) ? (string) $kb_asset['version'] : POWER_HUB_VERSION;

		if ( file_exists( POWER_HUB_PLUGIN_DIR . 'admin/build/debug-knowledge-base.css' ) ) {
			wp_enqueue_style(
				'power-debug-kb',
				POWER_HUB_PLUGIN_URL . 'admin/build/debug-knowledge-base.css',
				array( 'wpe-design-system' ),
				$kb_version
			);
		}

		wp_enqueue_script(
			'power-debug-kb',
			POWER_HUB_PLUGIN_URL . 'admin/build/debug-knowledge-base.js',
			$kb_dependencies,
			$kb_version,
			true
		);

		wp_localize_script(
			'power-debug-kb',
			'powerKbDebug',
			array(
				'restUrl'   => esc_url_raw( rest_url( 'wpe-kb/v1' ) ),
				'nonce'     => wp_create_nonce( 'wp_rest' ),
				'connected' => (bool) get_option( 'wpe_auth_registered', false ),
			)
		);
	}

	/**
	 * Enqueue the Coworker debug-health bundle when available.
	 *
	 * @return void
	 */
	private static function enqueue_coworker_debug_assets(): void {
		if (
			! self::coworker_debug_available()
			|| ! class_exists( '\WPE\AI\Coworker\Assets' )
			|| ! \WPE\AI\Coworker\Assets::enqueue_app( 'power-debug-coworker', 'debug-health' )
		) {
			return;
		}

		wp_localize_script(
			'power-debug-coworker',
			'powerCoworker',
			\WPE\AI\Coworker\AdminPage::bootstrap_data()
		);
	}

	/**
	 * Render the debug modal — Hub settings page only.
	 *
	 * Guards get_current_screen() with function_exists() because screen.php
	 * is only loaded during full admin page requests.
	 *
	 * @return void
	 */
	public function render_debug_modal() {
		if ( ! self::debug_access_allowed() ) {
			return;
		}

		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( null === $screen || 'toplevel_page_' . Settings::MENU_SLUG !== $screen->id ) {
			return;
		}

		$public_key     = get_option( 'wpe_auth_public_key', '' );
		$coworker_debug = self::coworker_debug_available();

		?>
		<dialog aria-modal="true" id="power-debug-modal" class="wpe-modal-overlay wpe-modal-hidden wrap" aria-labelledby="power-debug-modal-title">
			<div class="wpe-modal wpe-modal-lg">
				<div class="wpe-modal-header">
					<h2 id="power-debug-modal-title" class="wpe-modal-title"><?php echo esc_html__( 'Power Debug', 'power' ); ?></h2>
					<button type="button" class="wpe-modal-close" id="power-debug-modal-close" aria-label="<?php echo esc_attr__( 'Close', 'power' ); ?>">
						<svg viewBox="0 0 18 18" fill="none" xmlns="http://www.w3.org/2000/svg"><path d="M13.5 4.5L4.5 13.5M4.5 4.5L13.5 13.5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
					</button>
				</div>
				<div class="wpe-modal-body">
					<div class="power-debug-tabs" role="tablist" aria-label="<?php echo esc_attr__( 'Debug sections', 'power' ); ?>">
						<button type="button" class="power-debug-tabs__tab power-debug-tabs__tab--active" role="tab" aria-selected="true" data-power-debug-tab="hub"><?php echo esc_html__( 'Hub', 'power' ); ?></button>
						<button type="button" class="power-debug-tabs__tab" role="tab" aria-selected="false" data-power-debug-tab="kb"><?php echo esc_html__( 'Knowledge Base', 'power' ); ?></button>
						<?php if ( $coworker_debug ) : ?>
						<button type="button" class="power-debug-tabs__tab" role="tab" aria-selected="false" data-power-debug-tab="coworker"><?php echo esc_html__( 'Coworker', 'power' ); ?></button>
						<?php endif; ?>
					</div>
					<div id="power-debug-panel-hub" class="power-debug-panel power-debug-panel--active" role="tabpanel">
						<div class="power-debug">
					<?php
					$this->render_environment_form( \WPE\AI\Auth\Core::active_environment(), \WPE\AI\Auth\Core::environments() );
					$this->render_debug_registration_section();
					$this->render_wp_account_mount();
					$this->render_debug_keypair_section( $public_key );
					$this->render_debug_access_token_section();
					$this->render_debug_service_section();
					?>

					<?php if ( ! empty( $public_key ) ) : ?>
						<h3 class="power-debug__heading"><?php echo esc_html__( 'Public Key (PEM)', 'power' ); ?></h3>
						<pre class="wpe-code-wrap"><?php echo esc_html( $public_key ); ?></pre>
					<?php endif; ?>
						</div>
					</div>
					<div id="power-debug-panel-kb" class="power-debug-panel" role="tabpanel" hidden>
						<div class="wp-engine-plugin-design-system">
							<div id="power-debug-kb-root"></div>
						</div>
					</div>
					<?php if ( $coworker_debug ) : ?>
					<div id="power-debug-panel-coworker" class="power-debug-panel" role="tabpanel" hidden>
						<div class="wp-engine-plugin-design-system power-coworker">
							<div id="power-debug-coworker-root"></div>
						</div>
					</div>
					<?php endif; ?>
				</div>
				<div class="wpe-modal-footer">
					<div class="wpe-modal-actions">
						<button type="button" class="wpe-button wpe-button-secondary wpe-button-sm power-debug-modal-close-btn"><?php echo esc_html__( 'Close', 'power' ); ?></button>
					</div>
				</div>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Render the Registration section of the debug modal.
	 *
	 * @return void
	 */
	private function render_debug_registration_section() {
		$client_id     = get_option( 'wpe_auth_client_id', '' );
		$key_id        = get_option( 'wpe_auth_key_id', '' );
		$account_id    = (string) get_option( 'wpe_auth_account_id', '' );
		$client_uri    = (string) get_option( 'wpe_auth_registration_client_uri', '' );
		$is_registered = (bool) get_option( 'wpe_auth_registered', false );

		?>
		<h3 class="power-debug__heading"><?php echo esc_html__( 'Registration', 'power' ); ?></h3>
		<dl class="wpe-dl wpe-dl-compact">
			<?php
			$this->render_debug_row( 'Registered', $is_registered ? 'Yes' : 'No' );
			$this->render_debug_row( 'Client ID', $client_id );
			$this->render_debug_row( 'Key ID', $key_id );
			$this->render_debug_row( 'Account ID', $account_id );
			$this->render_debug_row( 'Site URL', home_url() );
			$this->render_debug_row( 'Registration Client URI', $client_uri );
			?>
		</dl>
		<?php
	}

	/**
	 * Render the mount point for the Level 2 (WordPress Account) controls.
	 *
	 * The Overview bundle (`admin/build/admin.js`) renders the iwds connect
	 * button / connected badge into this node from the `powerHub` bootstrap
	 * data it already receives. The node only exists inside the debug modal,
	 * which is itself behind the WPE_HUB_DEBUG + capability gate.
	 *
	 * @return void
	 */
	private function render_wp_account_mount() {
		?>
		<div id="power-debug-wp-account-root"></div>
		<?php
	}

	/**
	 * Render the Keypair section of the debug modal.
	 *
	 * @param string $public_key The stored raw Ed25519 public key (32 bytes).
	 *
	 * @return void
	 */
	private function render_debug_keypair_section( string $public_key ) {
		$algorithm   = get_option( 'wpe_auth_algorithm', '' );
		$private_key = \WPE\AI\Auth\Crypto::decrypt_private_key( get_option( 'wpe_auth_private_key', '' ) );
		$kid         = (string) get_option( 'wpe_auth_key_id', '' );

		?>
		<h3 class="power-debug__heading"><?php echo esc_html__( 'Keypair', 'power' ); ?></h3>
		<dl class="wpe-dl wpe-dl-compact">
			<?php
			$this->render_debug_row( 'Algorithm', $algorithm );
			$this->render_debug_row( 'Private Key', ! empty( $private_key ) ? 'Present (' . strlen( $private_key ) . ' bytes)' : self::DEBUG_NOT_SET );
			$this->render_debug_row( 'Public Key', ! empty( $public_key ) ? 'Present (' . strlen( $public_key ) . ' bytes)' : self::DEBUG_NOT_SET );

			if ( ! empty( $public_key ) ) {
				$this->render_debug_row(
					'Public Key (base64url)',
					\WPE\AI\Auth\Core::instance()->crypto()->base64url_encode( $public_key )
				);
			}

			$this->render_debug_row( 'Key ID (kid)', '' !== $kid ? $kid : self::DEBUG_NOT_SET );
			?>
		</dl>
		<?php
	}

	/**
	 * Render the Access Token section of the debug modal.
	 *
	 * @return void
	 */
	private function render_debug_access_token_section() {
		$cached_raw    = get_transient( 'wpe_auth_access_token' );
		$has_token     = false !== $cached_raw;
		$cached_token  = '';
		$token_expires = 0;

		if ( $has_token ) {
			$envelope = json_decode( $cached_raw, true );
			if ( is_array( $envelope ) ) {
				if ( isset( $envelope['token'] ) ) {
					$cached_token = \WPE\AI\Auth\Crypto::decrypt_token( $envelope['token'] );
				}
				$token_expires = (int) ( $envelope['expires_at'] ?? 0 );
			}
		}

		?>
		<h3 class="power-debug__heading"><?php echo esc_html__( 'Access Token', 'power' ); ?></h3>
		<dl class="wpe-dl wpe-dl-compact">
			<?php
			$this->render_debug_row( 'Cached Token', $has_token ? 'Yes' : 'No' );

			if ( $has_token && '' !== $cached_token ) {
				$this->render_debug_token_payload_rows( $cached_token );
			}

			if ( $token_expires > 0 ) {
				$this->render_debug_row( 'Cache Expires At', gmdate( 'Y-m-d H:i:s T', $token_expires ) );
				$remaining = $token_expires - time();
				$this->render_debug_row( 'Cache TTL Remaining', $remaining > 0 ? $remaining . 's' : 'Expired' );
			} else {
				$this->render_debug_row( 'Cache Expires At', self::DEBUG_NOT_SET );
			}
			?>
		</dl>
		<?php
	}

	/**
	 * Render decoded JWT payload rows for a cached access token.
	 *
	 * @param string $token The raw JWT token string.
	 *
	 * @return void
	 */
	private function render_debug_token_payload_rows( string $token ) {
		$parts = explode( '.', $token );

		if ( 3 !== count( $parts ) ) {
			return;
		}

		$padded  = strtr( $parts[1], '-_', '+/' );
		$padding = strlen( $padded ) % 4;
		if ( 0 !== $padding ) {
			$padded .= str_repeat( '=', 4 - $padding );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding JWT payload for debug display.
		$payload = json_decode( base64_decode( $padded ), true );

		if ( ! is_array( $payload ) ) {
			return;
		}

		if ( isset( $payload['jti'] ) && is_scalar( $payload['jti'] ) ) {
			$this->render_debug_row( 'Token JTI', (string) $payload['jti'] );
		}

		if ( isset( $payload['exp'] ) && is_numeric( $payload['exp'] ) ) {
			$this->render_debug_row( 'Token Expires At', gmdate( 'Y-m-d H:i:s T', (int) $payload['exp'] ) );
		}
	}

	/**
	 * Render the Service Configuration section of the debug modal.
	 *
	 * @return void
	 */
	private function render_debug_service_section() {
		$oauth_baseurl      = \WPE\AI\Auth\Core::oauth_ext_base_url();
		$gateway_url        = \WPE\AI\Auth\Core::gateway_url();
		$catalog_url        = \WPE\AI\Auth\Core::catalog_url();
		$catalog_public_url = (string) get_option( 'wpe_auth_service_public_url', $catalog_url );
		$oauth_overridden   = '' !== (string) get_option( 'wpe_auth_oauth_ext_base_url', '' );
		$gw_overridden      = '' !== (string) get_option( 'wpe_ai_gateway_url', '' );
		$catalog_overridden = '' !== (string) get_option( 'wpe_auth_service_url', '' );

		$resolved       = \WPE\AI\Auth\Core::instance()->discovery()->token_endpoint();
		$token_endpoint = is_wp_error( $resolved ) ? self::DEBUG_NOT_SET : $resolved;

		?>
		<h3 class="power-debug__heading"><?php echo esc_html__( 'Service Configuration', 'power' ); ?></h3>
		<dl class="wpe-dl wpe-dl-compact">
			<?php
			$this->render_debug_row( 'Plugin Version', POWER_HUB_VERSION );
			$this->render_debug_row( 'Site Catalog URL (internal)', $catalog_url . ( $catalog_overridden ? ' (option override)' : '' ) );
			$this->render_debug_row( 'Site Catalog URL (public)', $catalog_public_url );
			$this->render_debug_row( 'OAuth-ext Base URL', $oauth_baseurl . ( $oauth_overridden ? ' (option override)' : '' ) );
			$this->render_debug_row( 'OAuth-ext Token Endpoint', $token_endpoint );
			$this->render_debug_row( 'OAuth-ext Resource', \WPE\AI\Auth\Core::OAUTH_EXT_RESOURCE );
			$this->render_debug_row( 'OAuth-ext Scope', \WPE\AI\Auth\Core::OAUTH_EXT_SCOPE );
			$this->render_debug_row( 'AI Gateway URL', $gateway_url . ( $gw_overridden ? ' (option override)' : '' ) );
			$this->render_debug_row( 'libsodium Extension', function_exists( 'sodium_crypto_sign_keypair' ) ? 'Loaded' : 'Missing' );
			$this->render_debug_row( 'PHP Version', phpversion() );
			$this->render_debug_row( 'WordPress Version', get_bloginfo( 'version' ) );
			?>
		</dl>
		<?php
	}

	/**
	 * Render the active-environment selector form.
	 *
	 * Save updates `wpe_auth_active_environment` and clears any per-URL
	 * overrides so the env's URLs take effect cleanly. Discovery cache
	 * is flushed too.
	 *
	 * @param string                                                                                                    $active_env_key Currently selected env key.
	 * @param array<string, array{label: string, oauth_ext_base_url: string, gateway_url: string, catalog_url: string}> $environments   Available environments.
	 *
	 * @return void
	 */
	private function render_environment_form( string $active_env_key, array $environments ) {
		?>
		<h3 class="power-debug__heading"><?php echo esc_html__( 'Switch Environment', 'power' ); ?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="power-debug__form" onsubmit="return confirm('<?php echo esc_js( __( 'Switching environment will disconnect this site and clear its Knowledge Base configuration. It re-registers against the new environment on next load. Continue?', 'power' ) ); ?>');">
			<?php wp_nonce_field( self::SAVE_ACTIVE_ENVIRONMENT_ACTION, '_wpnonce' ); ?>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTIVE_ENVIRONMENT_ACTION ); ?>" />
			<select name="environment" class="wpe-input">
				<?php foreach ( $environments as $key => $env ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $key, $active_env_key ); ?>>
						<?php echo esc_html( $env['label'] ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="wpe-button wpe-button-primary wpe-button-sm">
				<?php echo esc_html__( 'Save', 'power' ); ?>
			</button>
			<p class="power-debug__help">
				<?php echo esc_html__( 'Changing the environment disconnects the site (revokes + clears its registration) and clears its Knowledge Base configuration, so it re-registers and re-binds against the new environment on next load. Saving also flushes the discovery cache. Per-URL overrides (shown below as "(option override)") still win when set — clear them via wp-cli or wp-config to fall back to the env defaults.', 'power' ); ?>
			</p>
		</form>
		<?php
	}

	/**
	 * Persist the active environment selection.
	 *
	 * Wired to admin_post_<self::SAVE_ACTIVE_ENVIRONMENT_ACTION>.
	 *
	 * @return void
	 */
	public function handle_active_environment_save() {
		if ( ! self::debug_access_allowed() ) {
			wp_die( esc_html__( 'Permission denied.', 'power' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::SAVE_ACTIVE_ENVIRONMENT_ACTION );

		$submitted = isset( $_POST['environment'] )
			? sanitize_key( wp_unslash( (string) $_POST['environment'] ) )
			: '';

		if ( isset( \WPE\AI\Auth\Core::environments()[ $submitted ] ) ) {
			// Switching environments invalidates the current registration: the
			// client_id, tokens and project were issued by the OLD environment and
			// won't authenticate against the new one. Disconnect first — best-effort
			// revoke at the old environment, then clear local credentials — so the
			// site re-registers cleanly against the new environment. Run before the
			// option flip so deregistration targets the old environment's gateway.
			if ( \WPE\AI\Auth\Core::active_environment() !== $submitted ) {
				$client_id = (string) get_option( 'wpe_auth_client_id', '' );
				if ( '' !== $client_id ) {
					$deregistered = \WPE\AI\Auth\Core::deregister_catalog( $client_id );
					if ( is_wp_error( $deregistered ) ) {
						$this->warn_registration_stranded( $client_id, $deregistered );
					}
				}
				// Cleared even when the deregistration above failed, unlike an
				// ordinary disconnect. These credentials were issued by the old
				// environment and cannot authenticate against the new one, so
				// keeping them to preserve a retry would leave the site unable to
				// talk to either environment — and would trap a developer in a
				// broken environment, which is the one thing this switch exists to
				// escape. The old registration may be left stranded; the notice
				// above says so, with the client_id needed to clean it up.
				\WPE\AI\Auth\Core::clear_registration();
				$this->clear_knowledge_base_state();
				// The new environment is a different console/project, so the
				// site is onboarding from scratch: show first-run again after
				// it re-connects, exactly as an explicit disconnect does.
				FirstRun::reset();
			}

			update_option( 'wpe_auth_active_environment', $submitted, false );
			// Per-URL overrides (wpe_auth_oauth_ext_base_url, wpe_ai_gateway_url,
			// wpe_auth_service_url) are intentionally preserved: the docker
			// compose seed uses wpe_ai_gateway_url and wpe_auth_service_url
			// to route the gateway and registration service to local
			// containers. Wiping them here would silently re-route requests
			// at the cloud env and 401 because the per-site DCR client has
			// no project/scope grants there. Surface the override state
			// in the Service Configuration section instead.
			\WPE\AI\Auth\Core::flush_discovery_cache();
		}

		$referer = wp_get_referer();
		wp_safe_redirect( false !== $referer ? $referer : admin_url() );
		exit;
	}

	/**
	 * Tell the admin that the old environment still holds this registration.
	 *
	 * The switch goes ahead regardless, so this is the only record that the
	 * remote half of the disconnect did not happen. It carries the client_id
	 * because that is what an operator needs to deregister the site manually at
	 * the old environment's console.
	 *
	 * @param string    $client_id The registration left behind at the old environment.
	 * @param \WP_Error $error     Why the deregistration failed.
	 *
	 * @return void
	 */
	private function warn_registration_stranded( string $client_id, \WP_Error $error ) {
		set_transient(
			'wpe_hub_admin_error_' . get_current_user_id(),
			sprintf(
				/* translators: 1: site client ID, 2: error message */
				__(
					'Environment switched, but the previous environment could not be told to disconnect, so registration %1$s may still be listed there and needs removing by hand: %2$s',
					'power'
				),
				$client_id,
				$error->get_error_message()
			),
			self::STRANDED_NOTICE_TTL
		);
	}

	/**
	 * Forget local Knowledge Base state so the next run re-binds cleanly.
	 *
	 * The bound collection, sync cursor + lock, enabled flag, and indexed
	 * post-type selection were created against the previous environment's gateway
	 * and project, so they must not carry over after an environment switch.
	 * Local-only (no network): the old environment's collection is left in place;
	 * a fresh collection is bound on the new environment on the next index run.
	 * Guarded with class_exists so this is a no-op when the KB libraries are
	 * absent.
	 *
	 * @return void
	 */
	private function clear_knowledge_base_state() {
		if ( class_exists( '\WPE\AI\KnowledgeBase\Sync\CollectionManager' ) ) {
			delete_option( \WPE\AI\KnowledgeBase\Sync\CollectionManager::OPTION_BINDING );
		}

		if ( class_exists( '\WPE\AI\KnowledgeBase\Sync\SyncState' ) ) {
			delete_option( \WPE\AI\KnowledgeBase\Sync\SyncState::OPTION );
			delete_transient( \WPE\AI\KnowledgeBase\Sync\SyncState::LOCK );
		}

		if ( class_exists( '\WPE\AI\KnowledgeBase\Sync\Hooks' ) ) {
			delete_option( \WPE\AI\KnowledgeBase\Sync\Hooks::OPTION_ENABLED );
		}

		if ( class_exists( '\WPE\AI\KnowledgeBase\Sync\Settings' ) ) {
			delete_option( \WPE\AI\KnowledgeBase\Sync\Settings::OPTION_POST_TYPES );
		}
	}

	/**
	 * Render a single debug table row.
	 *
	 * @param string $label The row label.
	 * @param string $value The row value.
	 *
	 * @return void
	 */
	private function render_debug_row( string $label, string $value ) {
		$display     = '' !== $value ? $value : '(empty)';
		$value_class = '' === $value ? ' power-debug-empty' : '';

		?>
		<dl class="wpe-dl-row">
			<dt class="wpe-dl-label"><?php echo esc_html( $label ); ?></dt>
			<dd class="wpe-dl-value<?php echo esc_attr( $value_class ); ?>"><?php echo esc_html( $display ); ?></dd>
		</dl>
		<?php
	}
}
