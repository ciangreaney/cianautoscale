<?php
/**
 * Shared navigation bar for WP Engine Hub admin pages.
 *
 * @package WPE\AI\Power
 */

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Class Navigation
 *
 * Single source of truth for the dark blue top navigation bar shared across
 * all Hub admin pages. Use render() for standard settings pages; use
 * render_logo() when a page needs to compose its own full nav bar (e.g.
 * AI Playground which has unique tab items and a custom right side).
 */
class Navigation {

	/**
	 * URL of the canonical horizontal WP Engine logo used in the nav bar.
	 * Populated on first call to logo_url().
	 *
	 * @var string
	 */
	private static $logo_url = '';

	/**
	 * Returns the URL to the Hub's horizontal logo image.
	 *
	 * @return string
	 */
	public static function logo_url(): string {
		if ( '' === self::$logo_url ) {
			self::$logo_url = POWER_HUB_PLUGIN_URL . 'admin/images/wpe-logo-horizontal.svg';
		}

		return self::$logo_url;
	}

	/**
	 * Renders the standard logo block: horizontal wordmark + Beta badge.
	 *
	 * Intended to be called inside a .wpe-navigation__logo wrapper by pages
	 * that compose their own full nav bar.
	 *
	 * @param string $alt Translatable alt text for the logo image.
	 * @return void
	 */
	public static function render_logo( string $alt ): void {
		?>
		<img
			src="<?php echo esc_url( self::logo_url() ); ?>"
			alt="<?php echo esc_attr( $alt ); ?>"
			class="power-logo-horizontal"
			width="140"
			height="45"
		/>
		<span class="wpe-badge-beta wpe-badge-inline"><?php echo esc_html__( 'Beta', 'power' ); ?></span>
		<?php
	}

	/**
	 * Renders the full navigation bar for standard settings pages.
	 *
	 * Right-side layout: status block (with optional project name and
	 * disconnect link) → separator → "Manage in Console" link.
	 *
	 * @param bool   $is_connected         Whether the site is connected to WP Engine.
	 * @param string $console_url          Console URL shown in the "Manage in Console" link.
	 * @param string $disconnect_nonce_action Nonce action for the disconnect form, or '' to omit.
	 * @return void
	 */
	public static function render( bool $is_connected, string $console_url = '', string $disconnect_nonce_action = '' ): void {
		$status           = self::connection_status_presentation( $is_connected );
		$show_disconnect  = $is_connected && '' !== $disconnect_nonce_action;
		$show_project_row = '' !== $status['project_name'] || $show_disconnect;

		?>
		<div class="wpe-navigation wpe-navigation--fluid">
			<div class="wpe-navigation__gradient"></div>
			<div class="wpe-navigation__bar">
				<div class="wpe-navigation__left">
					<div class="wpe-navigation__logo">
						<?php self::render_logo( __( 'WP Engine Hub', 'power' ) ); ?>
					</div>
				</div>
				<div class="wpe-navigation__right">
					<div class="power-nav__status">
						<div class="power-nav__status-row">
							<span class="power-status-dot <?php echo esc_attr( $status['dot_class'] ); ?>" aria-hidden="true"></span>
							<span class="power-nav__status-label"><?php echo esc_html( $status['status_label'] ); ?></span>
						</div>
						<?php if ( $show_project_row ) : ?>
							<?php
							self::render_project_row(
								$status['project_name'],
								$show_disconnect,
								$disconnect_nonce_action
							);
							?>
						<?php endif; ?>
					</div>
					<?php if ( '' !== $console_url ) : ?>
						<span class="power-nav__separator" aria-hidden="true"></span>
						<a href="<?php echo esc_url( $console_url ); ?>" target="_blank" rel="noopener noreferrer" class="power-nav__console-link">
							<?php echo esc_html__( 'Manage in Console', 'power' ); ?>
							<span class="wpe-icon wpe-icon-sm wpe-icon-external-link" aria-hidden="true"></span>
						</a>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Resolve the status-dot presentation for the current connection state.
	 *
	 * @param bool $is_connected Whether the site is connected.
	 *
	 * @return array{dot_class: string, status_label: string, project_name: string}
	 */
	private static function connection_status_presentation( bool $is_connected ): array {
		$has_error = (bool) get_option( 'wpe_auth_registration_error', false );

		if ( $is_connected ) {
			return array(
				'dot_class'    => 'power-status-dot--connected',
				'status_label' => __( 'Site connected', 'power' ),
				'project_name' => (string) get_option( 'wpe_auth_project_name', '' ),
			);
		}

		if ( $has_error ) {
			return array(
				'dot_class'    => 'power-status-dot--error',
				'status_label' => __( 'Connection Failed', 'power' ),
				'project_name' => '',
			);
		}

		return array(
			'dot_class'    => 'power-status-dot--not-connected',
			'status_label' => __( 'Not Connected', 'power' ),
			'project_name' => '',
		);
	}

	/**
	 * Render the optional project-name / disconnect row.
	 *
	 * @param string $project_name            Connected project name, if any.
	 * @param bool   $show_disconnect         Whether to show the disconnect form.
	 * @param string $disconnect_nonce_action Nonce action for disconnect.
	 *
	 * @return void
	 */
	private static function render_project_row(
		string $project_name,
		bool $show_disconnect,
		string $disconnect_nonce_action
	): void {
		?>
		<div class="power-nav__project-row">
			<?php
			$printed_segment = false;
			?>
			<?php if ( '' !== $project_name ) : ?>
				<span class="power-nav__project"><?php echo esc_html( $project_name ); ?></span>
				<?php $printed_segment = true; ?>
			<?php endif; ?>
			<?php if ( $show_disconnect ) : ?>
				<?php if ( $printed_segment ) : ?>
					<span class="power-nav__project-sep" aria-hidden="true">|</span>
				<?php endif; ?>
				<form id="power-disconnect-form" method="post" class="power-nav__disconnect-form">
					<?php wp_nonce_field( $disconnect_nonce_action, '_wpnonce' ); ?>
					<input type="hidden" name="wpe_hub_action" value="disconnect" />
					<button type="button" id="power-disconnect-btn" class="power-nav__disconnect-btn">
						<?php esc_html_e( 'Disconnect site', 'power' ); ?>
					</button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}
}
