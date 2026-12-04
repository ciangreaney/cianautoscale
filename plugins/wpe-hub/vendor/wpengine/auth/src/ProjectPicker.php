<?php
/**
 * Connect processing step between OAuth handshake and /sites POST.
 *
 * Available to every host plugin via the wpe-auth-core library. After OAuth
 * completes, the connect flow redirects here (?wpe_auth_pick_project=1) so
 * admin_init can resolve the account's implicit default project and finalize
 * site registration without showing a project picker — mirroring Console,
 * where projects are internal plumbing (see resolveDefaultProject.ts).
 *
 * On success the user is redirected away immediately. Error and recovery
 * panels reuse `.wpe-auth-picker` markup; baseline CSS lives in assets/css/.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the account default project and finalizes site registration during connect.
 *
 * Projects are not user-facing in Console (flat /sites, /usage routes) or in
 * WordPress connect — the site binds to the implicit default workspace.
 */
class ProjectPicker {

	/**
	 * Capability required to access the connect processing page.
	 *
	 * @var string
	 */
	const REQUIRED_CAPABILITY = 'manage_options';

	/**
	 * Query arg that triggers connect processing on the connect page.
	 *
	 * @var string
	 */
	const QUERY_ARG = 'wpe_auth_pick_project';

	/**
	 * Default project name created when an account has no existing projects.
	 *
	 * @var string
	 */
	const DEFAULT_PROJECT_NAME = 'Default project';

	/**
	 * Transient key prefix for auto-create error messages (keyed by user ID).
	 *
	 * @var string
	 */
	const AUTO_CREATE_ERROR_TRANSIENT = 'wpe_auth_picker_auto_create_error_';

	/**
	 * Transient key prefix for the post-connect success notice (keyed by user ID).
	 * Consumed by the host plugin's settings page (e.g. wpe-hub).
	 *
	 * @var string
	 */
	const CONNECTED_SUCCESS_TRANSIENT = 'wpe_auth_admin_success_';

	/**
	 * Finalize/mint failures that must redirect away from the processing page.
	 *
	 * @var list<string>
	 */
	const TERMINAL_CONNECT_ERROR_CODES = array(
		'wpe_auth_pending_missing',
		'wpe_auth_site_copied',
		'wpe_auth_pending_pubkey_decode_failed',
		'wpe_auth_pending_key_decrypt_failed',
	);

	/**
	 * Register connect-processing hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'admin_init', array( $this, 'maybe_auto_create_project' ) );
	}

	/**
	 * Fires on admin_init — before any HTML is output.
	 *
	 * Mirrors Console ProjectsContext: auto-create "Default project" when the
	 * account has none, otherwise resolve the implicit default and finalize.
	 * On success redirects straight to the connected state without UI.
	 *
	 * @return void
	 */
	public function maybe_auto_create_project(): void {
		$access_token = $this->resolve_auto_create_access_token();

		if ( null === $access_token ) {
			return;
		}

		$projects = $this->list_account_projects( $access_token );

		if ( null === $projects ) {
			return;
		}

		if ( ! empty( $projects ) ) {
			$this->finalize_with_existing_projects( $projects );
			return;
		}

		$this->create_and_finalize_default_project( $access_token );
	}

	/**
	 * Resolve a bearer token for connect processing, or null when preconditions fail.
	 *
	 * @return string|null Access token when connect processing should proceed.
	 */
	private function resolve_auto_create_access_token(): ?string {
		if ( ! $this->should_render() || ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return null;
		}

		if ( null === Core::instance()->pending_connect()->load() ) {
			return null;
		}

		$access_token = Core::instance()->register()->mint_token_for_pending();

		if ( is_wp_error( $access_token ) ) {
			if ( $this->is_terminal_connect_error( $access_token ) ) {
				$this->redirect_terminal_connect_error( $access_token );
			}

			return null;
		}

		return $access_token;
	}

	/**
	 * List projects for the account, or null when the API call fails.
	 *
	 * @param string $access_token Bearer token for project APIs.
	 *
	 * @return array<int, array<string, mixed>>|null Project rows, or null on list error.
	 */
	private function list_account_projects( string $access_token ): ?array {
		$list_result = Core::instance()->client()->list_projects(
			Core::gateway_url(),
			$access_token
		);

		if ( is_wp_error( $list_result ) ) {
			return null;
		}

		return isset( $list_result['projects'] ) && is_array( $list_result['projects'] )
			? $list_result['projects']
			: array();
	}

	/**
	 * When the account already has projects, resolve the default and finalize.
	 *
	 * @param array<int, array<string, mixed>> $projects List of {id, name} entries.
	 *
	 * @return void
	 */
	private function finalize_with_existing_projects( array $projects ): void {
		$default = $this->resolve_default_project( $projects );

		if ( null === $default ) {
			return;
		}

		$this->finalize_auto_created( $default );
	}

	/**
	 * Create "Default project" when the account has none, then finalize.
	 *
	 * @param string $access_token Bearer token for project APIs.
	 *
	 * @return void
	 */
	private function create_and_finalize_default_project( string $access_token ): void {
		$created = Core::instance()->client()->create_project(
			Core::gateway_url(),
			$access_token,
			self::DEFAULT_PROJECT_NAME
		);

		if ( is_wp_error( $created ) ) {
			$this->handle_default_project_create_error( $created, $access_token );
			return;
		}

		$this->finalize_auto_created( $created );
	}

	/**
	 * Handle create_project() failure, including duplicate-name recovery.
	 *
	 * @param WP_Error $created      Error from create_project().
	 * @param string   $access_token Bearer token for project APIs.
	 *
	 * @return void
	 */
	private function handle_default_project_create_error( WP_Error $created, string $access_token ): void {
		$data   = $created->get_error_data();
		$status = is_array( $data ) && isset( $data['status_code'] ) ? (int) $data['status_code'] : 0;

		if ( 400 === $status && $this->try_finalize_duplicate_default_project( $access_token ) ) {
			return;
		}

		$this->store_auto_create_error();
	}

	/**
	 * Resolve the account's implicit default project.
	 *
	 * Mirrors Console resolveDefaultProject() — projects are internal plumbing;
	 * users do not pick a project in Console (flat /sites, /usage routes) or WP connect.
	 * Keep resolution order in sync with frontend/console/src/projects/resolveDefaultProject.ts.
	 *
	 * @param array<int, array<string, mixed>> $projects List of {id, name} entries.
	 *
	 * @return array<string, mixed>|null Selected project row, or null when the list is empty.
	 */
	private function resolve_default_project( array $projects ): ?array {
		foreach ( $projects as $project ) {
			if ( isset( $project['name'] ) && self::DEFAULT_PROJECT_NAME === (string) $project['name'] ) {
				return $project;
			}
		}

		return ! empty( $projects ) ? $projects[0] : null;
	}

	/**
	 * When create_project returns 400 (duplicate name), re-list and finalize the existing project.
	 *
	 * @param string $access_token Bearer token for project APIs.
	 *
	 * @return bool True when an existing project was finalized.
	 */
	private function try_finalize_duplicate_default_project( string $access_token ): bool {
		$retry = Core::instance()->client()->list_projects(
			Core::gateway_url(),
			$access_token
		);

		if ( is_wp_error( $retry ) ) {
			return false;
		}

		$existing = isset( $retry['projects'] ) && is_array( $retry['projects'] )
			? $retry['projects']
			: array();

		if ( empty( $existing ) ) {
			return false;
		}

		$default = $this->resolve_default_project( $existing );

		if ( null === $default ) {
			return false;
		}

		$this->finalize_auto_created( $default );
		return true;
	}

	/**
	 * Success notice for the post-connect toast.
	 *
	 * Projects are hidden from users — omit project details for the implicit
	 * default workspace. Legacy accounts bound to a differently named project
	 * get an explicit (but minimal) confirmation.
	 *
	 * @param array<string, mixed> $project Project array with optional 'name' key.
	 *
	 * @return string Empty for the default project; otherwise a short connected message.
	 */
	private function connected_success_message( array $project ): string {
		$name = isset( $project['name'] ) ? sanitize_text_field( (string) $project['name'] ) : '';

		if ( '' === $name || self::DEFAULT_PROJECT_NAME === $name ) {
			return '';
		}

		return sprintf(
			/* translators: %s: project name */
			__( 'Connected to your %s project', 'wpe-auth-core' ),
			$name
		);
	}

	/**
	 * Store the auto-create failure transient shown on the empty-state panel.
	 *
	 * @return void
	 */
	private function store_auto_create_error(): void {
		set_transient(
			self::AUTO_CREATE_ERROR_TRANSIENT . get_current_user_id(),
			__( 'Could not create a default project. Please try again or open the Console to create one manually.', 'wpe-auth-core' ),
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * Store the project name, call finalize_with_project(), and redirect.
	 *
	 * On finalize failure, stores an error transient and returns so render()
	 * can display the fallback error panel.
	 *
	 * @param array<string, mixed> $project Project array with at minimum 'id' and 'name' keys.
	 *
	 * @return void
	 */
	private function finalize_auto_created( array $project ): void {
		$project_id = isset( $project['id'] ) ? sanitize_text_field( (string) $project['id'] ) : '';

		if ( '' === $project_id ) {
			return;
		}

		// Capture return_to BEFORE finalize clears the pending transient.
		$return_to = $this->connect_return_to();

		$this->remember_project_names( array( $project ) );

		$result = Core::instance()->register()->finalize_with_project( $project_id );

		if ( is_wp_error( $result ) ) {
			if ( $this->is_terminal_connect_error( $result ) ) {
				$this->redirect_terminal_connect_error( $result, $return_to );
			}

			set_transient(
				self::AUTO_CREATE_ERROR_TRANSIENT . get_current_user_id(),
				$result->get_error_message(),
				MINUTE_IN_SECONDS
			);

			return;
		}

		set_transient(
			self::CONNECTED_SUCCESS_TRANSIENT . get_current_user_id(),
			$this->connected_success_message( $project ),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( $return_to );
		exit;
	}

	/**
	 * Whether a connect error must redirect to return_to instead of retry UI.
	 *
	 * @param WP_Error $error Error from mint_token_for_pending() or finalize_with_project().
	 *
	 * @return bool
	 */
	private function is_terminal_connect_error( WP_Error $error ): bool {
		return in_array( $error->get_error_code(), self::TERMINAL_CONNECT_ERROR_CODES, true );
	}

	/**
	 * Redirect away from connect processing with a host-visible admin error.
	 *
	 * @param WP_Error    $error     Terminal connect failure.
	 * @param string|null $return_to Optional override; defaults to pending return_to.
	 *
	 * @return void
	 */
	private function redirect_terminal_connect_error( WP_Error $error, ?string $return_to = null ): void {
		set_transient(
			'wpe_auth_admin_error_' . get_current_user_id(),
			$error->get_error_message(),
			MINUTE_IN_SECONDS
		);

		wp_safe_redirect( $return_to ?? $this->connect_return_to() );
		exit;
	}

	/**
	 * Host return URL captured from pending connect, or the connect page.
	 *
	 * @return string
	 */
	private function connect_return_to(): string {
		$pending = Core::instance()->pending_connect()->load();

		return is_array( $pending ) && ! empty( $pending['return_to'] )
			? (string) $pending['return_to']
			: $this->connect_page_url();
	}

	/**
	 * Whether the connect-processing step is active on this request.
	 *
	 * @return bool
	 */
	public function should_render(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing flag.
		return ! empty( $_GET[ self::QUERY_ARG ] );
	}

	/**
	 * Structured connect-processing state for host-plugin React UI.
	 *
	 * Returns null when the connect-processing query arg is absent. When
	 * present, returns a panel key plus URLs/messages the host renders.
	 *
	 * @return array<string, mixed>|null
	 */
	public function connect_processing_payload(): ?array {
		if ( ! $this->should_render() ) {
			return null;
		}

		if ( ! current_user_can( self::REQUIRED_CAPABILITY ) ) {
			return array(
				'panel' => 'forbidden',
			);
		}

		$connect_url = Connect::start_url();
		$refresh_url = $this->connect_processing_url();
		$console     = Core::console_url();
		$console_url = '' !== $console ? trailingslashit( $console ) : '';

		$pending = Core::instance()->pending_connect()->load();

		if ( null === $pending ) {
			return array(
				'panel'      => 'session_expired',
				'connectUrl' => \esc_url_raw( $connect_url ),
			);
		}

		$projects = $this->resolve_projects_for_state();

		if ( is_wp_error( $projects ) ) {
			$data   = $projects->get_error_data();
			$status = is_array( $data ) && isset( $data['status_code'] ) ? (int) $data['status_code'] : 0;

			if ( 401 === $status || 403 === $status ) {
				Core::instance()->pending_connect()->clear();

				return array(
					'panel'      => 'reconnect_required',
					'connectUrl' => \esc_url_raw( $connect_url ),
				);
			}

			return array(
				'panel'      => 'load_error',
				'message'    => $projects->get_error_message(),
				'refreshUrl' => \esc_url_raw( $refresh_url ),
			);
		}

		if ( empty( $projects ) ) {
			$error = $this->consume_auto_create_error();

			return array(
				'panel'        => 'zero_projects',
				'consoleUrl'   => \esc_url_raw( $console_url ),
				'refreshUrl'   => \esc_url_raw( $refresh_url ),
				'errorMessage' => false !== $error ? (string) $error : '',
			);
		}

		$stored_error = $this->consume_auto_create_error();

		if ( false !== $stored_error ) {
			return array(
				'panel'      => 'load_error',
				'message'    => (string) $stored_error,
				'refreshUrl' => \esc_url_raw( $refresh_url ),
			);
		}

		return array(
			'panel'      => 'incomplete',
			'message'    => __( 'Could not finish connecting. Please try again.', 'wpe-auth-core' ),
			'refreshUrl' => \esc_url_raw( $refresh_url ),
		);
	}

	/**
	 * URL of the connect-processing step (?wpe_auth_pick_project=1).
	 *
	 * @return string
	 */
	public function connect_processing_url(): string {
		return $this->connect_page_url() . '&' . self::QUERY_ARG . '=1';
	}

	/**
	 * Load the project list for connect-processing state, without rendering UI.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function resolve_projects_for_state() {
		$access_token = Core::instance()->register()->mint_token_for_pending();

		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$projects_or_error = Core::instance()->client()->list_projects(
			Core::gateway_url(),
			$access_token
		);

		if ( is_wp_error( $projects_or_error ) ) {
			return $projects_or_error;
		}

		return isset( $projects_or_error['projects'] ) && is_array( $projects_or_error['projects'] )
			? $projects_or_error['projects']
			: array();
	}

	/**
	 * Read and clear the auto-create/finalize error transient for the current user.
	 *
	 * @return string|false Error message when set, false otherwise.
	 */
	private function consume_auto_create_error() {
		$transient_key = self::AUTO_CREATE_ERROR_TRANSIENT . get_current_user_id();
		$error         = get_transient( $transient_key );

		if ( false !== $error ) {
			delete_transient( $transient_key );
		}

		return $error;
	}

	/**
	 * Persist an id => name map of the listed projects into the pending
	 * transient so the chosen project's display name survives to finalize.
	 *
	 * Reloads pending fresh rather than reusing render()'s local copy, which
	 * is stale after mint_token_for_pending() may have re-stored a refreshed
	 * access token.
	 *
	 * @param array<int, array<string, mixed>> $projects List of {id, name} entries.
	 *
	 * @return void
	 */
	private function remember_project_names( array $projects ) {
		$pending = Core::instance()->pending_connect()->load();

		if ( null === $pending ) {
			return;
		}

		$names = array();

		foreach ( $projects as $project ) {
			$id = isset( $project['id'] ) ? (string) $project['id'] : '';

			if ( '' === $id ) {
				continue;
			}

			$names[ $id ] = isset( $project['name'] ) ? sanitize_text_field( (string) $project['name'] ) : '';
		}

		$pending['project_names'] = $names;
		Core::instance()->pending_connect()->store( $pending );
	}

	/**
	 * URL of the connect-processing page itself.
	 *
	 * @return string
	 */
	private function connect_page_url(): string {
		$slug = apply_filters( 'wpe_auth_core_connect_page', Connect::DEFAULT_PAGE_SLUG );
		return admin_url( 'admin.php?page=' . rawurlencode( $slug ) );
	}
}
