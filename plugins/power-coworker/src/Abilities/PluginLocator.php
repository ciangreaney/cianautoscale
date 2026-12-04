<?php
/**
 * Resolves a caller-supplied plugin identifier to an installed plugin file.
 *
 * Split out of {@see Plugins} because both write abilities need the same
 * lookup, and because it is the security boundary in front of them: the model
 * names a plugin in whatever form it has to hand, and only a key that exists in
 * `get_plugins()` is ever handed back, so a crafted identifier cannot reach a
 * path outside the plugins directory. An identifier that matches nothing, or
 * matches more than one plugin, is refused with the candidates listed rather
 * than guessed at.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Class PluginLocator
 *
 * Turns a plugin_file, directory slug or display name into a plugin file.
 */
class PluginLocator {

	/**
	 * How many candidates an ambiguous-identifier error lists back to the
	 * caller before truncating. Bounded so a site with hundreds of plugins
	 * cannot flood the model's context with a single error.
	 *
	 * @var int
	 */
	const MAX_CANDIDATES = 10;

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
	 * Resolve the plugin named in an ability's input payload.
	 *
	 * @since 0.6.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return string|\WP_Error The plugin file, or WP_Error when it cannot be resolved.
	 */
	public function locate( $input ) {
		return $this->resolve( $this->requested_plugin( $input ) );
	}

	/**
	 * Read the caller's plugin identifier out of the input payload.
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return string Sanitised identifier, or '' when absent.
	 */
	private function requested_plugin( $input ): string {
		$input = is_array( $input ) ? $input : (array) $input;

		if ( ! isset( $input['plugin'] ) || ! is_scalar( $input['plugin'] ) ) {
			return '';
		}

		return trim( sanitize_text_field( (string) $input['plugin'] ) );
	}

	/**
	 * Resolve a caller-supplied identifier to an installed plugin file.
	 *
	 * Accepts the plugin file itself, the plugin's directory slug, or its
	 * display name (all matched ignoring case and punctuation).
	 *
	 * @param string $requested Caller-supplied identifier.
	 * @return string|\WP_Error The plugin file, or WP_Error when it cannot be resolved.
	 */
	private function resolve( string $requested ) {
		if ( '' === $requested ) {
			return new \WP_Error(
				'missing_plugin',
				__( 'Name the plugin to act on. Call power-coworker/list-plugins and pass the plugin_file value of the one you mean.', 'power-coworker' )
			);
		}

		$installed = $this->installed->all();
		if ( isset( $installed[ $requested ] ) ) {
			return $requested;
		}

		$matches = $this->match_plugins( $requested, $installed );
		if ( 1 === count( $matches ) ) {
			return (string) reset( $matches );
		}

		if ( count( $matches ) > 1 ) {
			return new \WP_Error(
				'plugin_ambiguous',
				sprintf(
					/* translators: %s: the identifier the caller supplied */
					__( '"%s" matches more than one installed plugin. Re-run with the exact plugin_file of the one you mean.', 'power-coworker' ),
					$requested
				),
				array( 'candidates' => $this->candidates( $matches ) )
			);
		}

		return new \WP_Error(
			'plugin_not_found',
			sprintf(
				/* translators: %s: the identifier the caller supplied */
				__( 'No installed plugin matches "%s". Call power-coworker/list-plugins to see every installed plugin and use its plugin_file value; this ability cannot install a plugin that is not already present.', 'power-coworker' ),
				$requested
			),
			array( 'requested' => $requested )
		);
	}

	/**
	 * Plugin files matching an identifier: exact name/slug matches when there
	 * are any, otherwise name substring matches.
	 *
	 * @param string                              $requested Caller-supplied identifier.
	 * @param array<string, array<string, mixed>> $installed Installed plugins keyed by plugin file.
	 * @return string[] Matching plugin files.
	 */
	private function match_plugins( string $requested, array $installed ): array {
		$needle  = $this->normalise( $requested );
		$exact   = array();
		$partial = array();

		foreach ( $installed as $file => $data ) {
			$file = (string) $file;
			$name = $this->normalise( isset( $data['Name'] ) ? (string) $data['Name'] : '' );

			if ( $needle === $name || $needle === $this->normalise( $this->installed->slug( $file ) ) ) {
				$exact[] = $file;
				continue;
			}

			if ( '' !== $needle && '' !== $name && false !== strpos( $name, $needle ) ) {
				$partial[] = $file;
			}
		}

		return array() !== $exact ? $exact : $partial;
	}

	/**
	 * Reduce matching plugin files to a bounded candidate list for an error.
	 *
	 * @param string[] $files Matching plugin files.
	 * @return array<int, array<string, string>> Candidate entries.
	 */
	private function candidates( array $files ): array {
		$candidates = array();

		foreach ( array_slice( $files, 0, self::MAX_CANDIDATES ) as $file ) {
			$candidates[] = array(
				'plugin_file' => $file,
				'name'        => $this->installed->name( $file ),
			);
		}

		return $candidates;
	}

	/**
	 * Lowercase, punctuation-free form of an identifier, so "EWWW Image
	 * Optimizer" and "ewww-image-optimizer" compare equal.
	 *
	 * @param string $value Raw identifier.
	 * @return string
	 */
	private function normalise( string $value ): string {
		return (string) preg_replace( '/[^a-z0-9]+/', '', strtolower( $value ) );
	}
}
