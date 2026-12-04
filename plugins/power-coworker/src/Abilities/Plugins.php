<?php
/**
 * Plugin inventory and lifecycle abilities.
 *
 * Registers three abilities: a read-only inventory of every installed plugin
 * with its update status, plus two write abilities that activate or update one
 * named plugin. Together they let a site-health conversation move from
 * describing a problem ("two plugins are out of date") to fixing it, without
 * ever exceeding what the signed-in WordPress user could already do in
 * wp-admin.
 *
 * This class owns registration and the capability/policy checks in front of
 * each ability; the work itself belongs to three collaborators, so each stays
 * small enough to read in one sitting:
 *
 * - {@see InstalledPlugins} reads what is installed and whether plugin files
 *   may be changed at all.
 * - {@see PluginInventory} builds the read-only list payload.
 * - {@see PluginLocator} turns a caller-supplied identifier into a plugin file.
 * - {@see PluginUpdater} runs the upgrade and describes the outcome.
 *
 * Capabilities are split the way WordPress splits them: `activate_plugins`
 * gates the inventory and activation, `update_plugins` gates the update.
 * WordPress withholds `update_plugins` entirely on a site that disallows file
 * modifications (DISALLOW_FILE_MODS), so a locked-down host fails the
 * permission check instead of starting an upgrade it cannot finish — and the
 * inventory reports `updates_allowed: false` so the agent can say so before
 * trying.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

use WPE\AI\Coworker\AbstractAbilityGroup;

defined( 'ABSPATH' ) || exit;

/**
 * Class Plugins
 *
 * Provides plugin inventory, activation and update abilities.
 */
class Plugins extends AbstractAbilityGroup {

	/**
	 * Ability category these abilities register under.
	 *
	 * @var string
	 */
	const CATEGORY = 'site-administration';

	/**
	 * Capability required to read the inventory and to activate a plugin. This
	 * is what wp-admin's Plugins screen itself requires.
	 *
	 * @var string
	 */
	const CAP_ACTIVATE = 'activate_plugins';

	/**
	 * Capability required to update a plugin. Distinct from CAP_ACTIVATE, and
	 * mapped to `do_not_allow` by WordPress when file modifications are off.
	 *
	 * @var string
	 */
	const CAP_UPDATE = 'update_plugins';

	/**
	 * Read access to the installed plugin set.
	 *
	 * @var InstalledPlugins
	 */
	private InstalledPlugins $installed;

	/**
	 * Resolves caller-supplied identifiers to plugin files.
	 *
	 * @var PluginLocator
	 */
	private PluginLocator $locator;

	/**
	 * Constructor.
	 *
	 * @since 0.6.0
	 */
	public function __construct() {
		$this->installed = new InstalledPlugins();
		$this->locator   = new PluginLocator();
	}

	/**
	 * Register the plugin inventory, activate and update abilities.
	 *
	 * @since 0.6.0
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! $this->is_abilities_api_available() ) {
			return;
		}

		$this->register_list_ability();
		$this->register_activate_ability();
		$this->register_update_ability();
	}

	/**
	 * Register the read-only inventory ability.
	 *
	 * @return void
	 */
	private function register_list_ability(): void {
		$this->register_ability(
			'power-coworker/list-plugins',
			array(
				'label'               => __( 'List plugins', 'power-coworker' ),
				'description'         => __( 'List every plugin installed on this WordPress site — active and inactive — with its version and update status. Takes no arguments and is never paginated, so the returned counts (total_count, active_count, inactive_count, updates_available_count) are the complete, exact figures and can be quoted directly. Each entry carries the plugin_file identifier (e.g. "akismet/akismet.php") that the activate and update abilities expect. update_status is one of "update-available", "up-to-date" or "unknown"; "unknown" means WordPress has not yet checked that plugin for updates (see update_check), not that it is current. Update data is read from the same cached WordPress update information the Plugins screen in wp-admin shows, so the two agree. updates_allowed reports whether this site permits plugin files to be changed at all.', 'power-coworker' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					// Cast to object so it serialises as `{}` — an empty PHP array
					// becomes JSON `[]`, which providers reject for `properties`.
					'properties' => (object) array(),
					// No-argument ability: it is readonly/idempotent, so the
					// Abilities API runs it over GET with no `input` query param,
					// which arrives as null. Without a default, core validates null
					// against `type: object` and fails ("input is not of type
					// object"). This default makes normalize_input() coerce a
					// null/absent input to an empty object before validation.
					'default'    => (object) array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'total_count'                 => array( 'type' => 'integer' ),
						'active_count'                => array( 'type' => 'integer' ),
						'inactive_count'              => array( 'type' => 'integer' ),
						'updates_available_count'     => array( 'type' => 'integer' ),
						'unknown_update_status_count' => array( 'type' => 'integer' ),
						'updates_allowed'             => array( 'type' => 'boolean' ),
						'update_check'                => array( 'type' => 'object' ),
						'plugins'                     => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'message'                     => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'list_plugins' ),
				'permission_callback' => static function () {
					return current_user_can( self::CAP_ACTIVATE );
				},
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the activate ability.
	 *
	 * @return void
	 */
	private function register_activate_ability(): void {
		$this->register_ability(
			'power-coworker/activate-plugin',
			array(
				'label'               => __( 'Activate plugin', 'power-coworker' ),
				'description'         => __( 'Activate one already-installed plugin on this live WordPress site. Identify it by the plugin_file from power-coworker/list-plugins (e.g. "akismet/akismet.php"), by its directory slug, or by its display name; an unknown or ambiguous identifier is rejected with the candidates listed rather than guessed at. Activation takes effect immediately for every visitor and runs the plugin\'s activation code, which may create database tables or schedule jobs; WordPress aborts and returns an error if activating the plugin would fatal. A plugin that is already active is left untouched and reported as "already_active". On a multisite network, plugins marked Network: true require the manage_network_plugins capability and are activated network-wide; a site administrator without that capability is refused, matching wp-admin. On a single-site install those plugins activate like any other. This cannot install a plugin that is not present on the site, and it cannot deactivate anything. Requires the activate_plugins capability.', 'power-coworker' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->identifier_schema(
					__( 'The plugin to activate: its plugin_file from list-plugins (e.g. "akismet/akismet.php"), its directory slug (e.g. "akismet"), or its display name (e.g. "Akismet Anti-spam"). Required.', 'power-coworker' )
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'     => array( 'type' => 'boolean' ),
						'status'      => array( 'type' => 'string' ),
						'plugin_file' => array( 'type' => 'string' ),
						'name'        => array( 'type' => 'string' ),
						'active'      => array( 'type' => 'boolean' ),
						'changed'     => array( 'type' => 'boolean' ),
						'warnings'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'message'     => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'activate_plugin' ),
				'permission_callback' => static function () {
					return current_user_can( self::CAP_ACTIVATE );
				},
				// `idempotent` is deliberately false even though a repeat call is a
				// no-op: the in-chat approval prompt is derived from these
				// annotations (see requiresConfirmation() in src-app/abilities.js),
				// and an idempotent hint would let an agent switch a plugin on
				// across a live site without ever asking the user.
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Register the update ability.
	 *
	 * @return void
	 */
	private function register_update_ability(): void {
		$this->register_ability(
			'power-coworker/update-plugin',
			array(
				'label'               => __( 'Update plugin', 'power-coworker' ),
				'description'         => __( 'Update one installed plugin to its latest available version on this live WordPress site, replacing the plugin\'s files on disk. There is no undo — WordPress keeps no copy of the previous version — so treat this as irreversible. When no update is available nothing is changed and the status is "already_up_to_date". The plugin stays in its current active or network-active state while files are replaced. Identify the plugin by the plugin_file from list-plugins, by its directory slug, or by its display name. Requires the update_plugins capability, which WordPress withholds when the site disallows file modifications (DISALLOW_FILE_MODS) or when WordPress cannot write plugin files directly (FTP/SSH filesystem) — in that case the host or site owner has to apply the update instead.', 'power-coworker' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->identifier_schema(
					__( 'The plugin to update: its plugin_file from list-plugins (e.g. "akismet/akismet.php"), its directory slug (e.g. "akismet"), or its display name (e.g. "Akismet Anti-spam"). Required.', 'power-coworker' )
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success'          => array( 'type' => 'boolean' ),
						'status'           => array( 'type' => 'string' ),
						'plugin_file'      => array( 'type' => 'string' ),
						'name'             => array( 'type' => 'string' ),
						'previous_version' => array( 'type' => 'string' ),
						'version'          => array( 'type' => 'string' ),
						'changed'          => array( 'type' => 'boolean' ),
						'active'           => array( 'type' => 'boolean' ),
						'reactivated'      => array( 'type' => 'boolean' ),
						'warnings'         => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'details'          => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
						'message'          => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'update_plugin' ),
				'permission_callback' => static function () {
					return current_user_can( self::CAP_UPDATE );
				},
				// Destructive: the upgrade overwrites the installed files and
				// WordPress cannot roll them back, so the in-chat approval prompt
				// must always fire (see requiresConfirmation() in
				// src-app/abilities.js).
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * Shared single-argument input schema for the write abilities.
	 *
	 * @param string $description Model-facing description of the `plugin` field.
	 * @return array<string, mixed> JSON Schema object.
	 */
	private function identifier_schema( string $description ): array {
		return array(
			'type'       => 'object',
			'required'   => array( 'plugin' ),
			'properties' => array(
				'plugin' => array(
					'type'        => 'string',
					'description' => $description,
				),
			),
		);
	}

	/**
	 * Build the complete plugin inventory.
	 *
	 * @since 0.6.0
	 *
	 * @return array<string, mixed> Inventory payload.
	 */
	public function list_plugins(): array {
		return ( new PluginInventory() )->payload();
	}

	/**
	 * Activate one installed plugin.
	 *
	 * @since 0.6.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array<string, mixed>|\WP_Error Activation outcome, or WP_Error on failure.
	 */
	public function activate_plugin( $input ) {
		$file = $this->locator->locate( $input );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		$name = $this->installed->name( $file );

		if ( \is_plugin_active( $file ) ) {
			return $this->already_active_result( $file, $name );
		}

		$network_wide = $this->should_network_activate( $file );
		if ( is_wp_error( $network_wide ) ) {
			return $network_wide;
		}

		// activate_plugin() loads the plugin in a sandboxed request first and
		// returns a WP_Error (without activating) if doing so would fatal. It
		// can also return unexpected_output after the plugin is already on.
		$activated = \activate_plugin( $file, '', (bool) $network_wide );
		$is_active = $this->plugin_is_active( $file );

		if ( is_wp_error( $activated ) && ! $is_active ) {
			return $this->activation_failed( $file, $name, $activated );
		}

		$warnings = array();
		$message  = sprintf(
			/* translators: %s: plugin name */
			__( '%s is now active on this site.', 'power-coworker' ),
			$name
		);

		if ( is_wp_error( $activated ) ) {
			$warnings[] = sprintf(
				/* translators: 1: plugin name, 2: reason reported by WordPress */
				__( '%1$s is active, but WordPress reported: %2$s', 'power-coworker' ),
				$name,
				$activated->get_error_message()
			);
			$message = $warnings[0];
		}

		return array(
			'success'     => true,
			'status'      => 'activated',
			'plugin_file' => $file,
			'name'        => $name,
			'active'      => $is_active,
			'changed'     => true,
			'warnings'    => $warnings,
			'message'     => $message,
		);
	}

	/**
	 * Outcome for a plugin that was already active, which is left untouched.
	 *
	 * @param string $file Plugin file.
	 * @param string $name Plugin display name.
	 * @return array<string, mixed>
	 */
	private function already_active_result( string $file, string $name ): array {
		return array(
			'success'     => true,
			'status'      => 'already_active',
			'plugin_file' => $file,
			'name'        => $name,
			'active'      => true,
			'changed'     => false,
			'warnings'    => array(),
			'message'     => sprintf(
				/* translators: %s: plugin name */
				__( '%s is already active. Nothing was changed.', 'power-coworker' ),
				$name
			),
		);
	}

	/**
	 * Error for an activation WordPress refused, leaving the plugin inactive.
	 *
	 * @param string    $file      Plugin file.
	 * @param string    $name      Plugin display name.
	 * @param \WP_Error $activated Error reported by activate_plugin().
	 * @return \WP_Error
	 */
	private function activation_failed( string $file, string $name, \WP_Error $activated ): \WP_Error {
		return new \WP_Error(
			'plugin_activation_failed',
			sprintf(
				/* translators: 1: plugin name, 2: reason reported by WordPress */
				__( '%1$s could not be activated and is still inactive: %2$s', 'power-coworker' ),
				$name,
				$activated->get_error_message()
			),
			array(
				'plugin_file' => $file,
				'reason'      => $activated->get_error_code(),
				'active'      => false,
			)
		);
	}

	/**
	 * Update one installed plugin to its latest available version.
	 *
	 * @since 0.6.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array<string, mixed>|\WP_Error Update outcome, or WP_Error on failure.
	 */
	public function update_plugin( $input ) {
		$file = $this->locator->locate( $input );
		if ( is_wp_error( $file ) ) {
			return $file;
		}

		// Belt and braces: the permission callback already fails closed on a
		// DISALLOW_FILE_MODS site, because WordPress maps update_plugins to
		// do_not_allow there. A filter can grant the capability while file
		// modifications stay off, so re-check before touching the filesystem and
		// name the real reason rather than failing halfway through an upgrade.
		if ( ! $this->installed->updates_allowed() ) {
			return new \WP_Error(
				'plugin_updates_disallowed',
				sprintf(
					/* translators: %s: plugin name */
					__( 'This site does not allow plugin files to be changed (DISALLOW_FILE_MODS), so %s cannot be updated from WordPress. Ask the host or site owner to apply the update.', 'power-coworker' ),
					$this->installed->name( $file )
				),
				array( 'plugin_file' => $file )
			);
		}

		return ( new PluginUpdater() )->update( $file );
	}

	/**
	 * Whether a plugin must be network-activated, or a WP_Error if the caller
	 * is not allowed to do that.
	 *
	 * `is_network_only_plugin()` only reads the Network header. Core forces
	 * network-wide activation — and wp-admin refuses a site administrator —
	 * only when `is_multisite()` is also true. On a single-site install the
	 * header is ignored and the plugin activates like any other.
	 *
	 * @param string $file Plugin file.
	 * @return bool|\WP_Error True to activate network-wide, false for this site, or WP_Error when refused.
	 */
	private function should_network_activate( string $file ) {
		if ( ! \is_multisite() || ! function_exists( 'is_network_only_plugin' ) || ! \is_network_only_plugin( $file ) ) {
			return false;
		}

		if ( ! current_user_can( 'manage_network_plugins' ) ) {
			return new \WP_Error(
				'plugin_network_only',
				sprintf(
					/* translators: %s: plugin name */
					__( '%s can only be activated from Network Admin. It is a network-only plugin.', 'power-coworker' ),
					$this->installed->name( $file )
				),
				array( 'plugin_file' => $file )
			);
		}

		return true;
	}

	/**
	 * Whether a plugin is currently active (site or network).
	 *
	 * @phpstan-impure Re-reads live state, which activate_plugin() mutates.
	 *
	 * @param string $file Plugin file.
	 * @return bool
	 */
	private function plugin_is_active( string $file ): bool {
		return \is_plugin_active( $file );
	}
}
