<?php
/**
 * WPE Auth Core — version-gated bootstrap loader.
 *
 * Each plugin that ships the auth core library includes this file early
 * in its main plugin file. The loader registers its bundled version and
 * path, then the first loader to run hooks `plugins_loaded` at priority
 * -999 to require the highest-versioned copy.
 *
 * Multiple plugins include separate copies of this file from different
 * paths, so every symbol must be guarded against redeclaration.
 *
 * Two generations of this loader exist in the wild. The pre-Composer one
 * shipped under `vendor-lib/wpe-auth-core/` and requires `wpe-auth-core.php`
 * from the winning path; this one lives in the `wpengine/auth` package and
 * requires `auth.php`. They share a registry and function names, so either
 * generation may be the one that owns the hook, and each may be handed the
 * other's directory as the winner. Nothing here may assume its own generation
 * won: resolve the entry file, and never require a path that is not readable.
 *
 * @package WPE\AI\Auth
 */

defined( 'ABSPATH' ) || exit;

if ( ! isset( $GLOBALS['wpe_auth_core_registered'] ) ) {
	$GLOBALS['wpe_auth_core_registered'] = array();
}

if ( ! function_exists( 'wpe_auth_core_register' ) ) {

	/**
	 * Register a bundled copy of WPE Auth Core.
	 *
	 * A pre-Composer loader may be the one that defines this function, so the
	 * signature is frozen — generation is recorded by the caller instead, via
	 * the `entry` key added below.
	 *
	 * @param string $path    Absolute path to the directory containing auth.php.
	 * @param string $version Semver version string from the VERSION file.
	 *
	 * @return void
	 */
	function wpe_auth_core_register( string $path, string $version ) {
		$GLOBALS['wpe_auth_core_registered'][] = array(
			'path'    => rtrim( $path, '/' ),
			'version' => $version,
		);
	}
}

if ( ! function_exists( 'wpe_auth_core_resolve_entry' ) ) {

	/**
	 * Resolve a registered copy to a readable entry file.
	 *
	 * A tagged (Composer-generation) copy resolves to its own entry and nothing
	 * else: the pre-Composer filename in that same directory is only a shim onto
	 * that entry, so treating it as an alternative would pick a file that cannot
	 * load and skip a copy that can. An untagged copy is pre-Composer, and gets
	 * both filenames so it loads whichever it actually shipped.
	 *
	 * @param array<string, string> $copy Registered copy: path, version, optional entry.
	 *
	 * @return string|null Absolute path to a readable entry file, or null when none exists.
	 */
	function wpe_auth_core_resolve_entry( array $copy ): ?string {
		$path = isset( $copy['path'] ) ? rtrim( (string) $copy['path'], '/' ) : '';

		if ( '' === $path ) {
			return null;
		}

		if ( isset( $copy['entry'] ) ) {
			$candidates = array( (string) $copy['entry'] );
		} else {
			$candidates = array( $path . '/auth.php', $path . '/wpe-auth-core.php' );
		}

		foreach ( $candidates as $candidate ) {
			if ( is_readable( $candidate ) ) {
				return $candidate;
			}
		}

		return null;
	}
}

/*
 * Detect version from the VERSION file adjacent to this loader and
 * register automatically.
 */
$wpe_auth_core_loader_dir     = __DIR__;
$wpe_auth_core_loader_version = trim( (string) file_get_contents( $wpe_auth_core_loader_dir . '/VERSION' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local VERSION file.

if ( '' !== $wpe_auth_core_loader_version ) {
	wpe_auth_core_register( $wpe_auth_core_loader_dir, $wpe_auth_core_loader_version );

	/*
	 * Tag this registration with its entry file. Only Composer-generation
	 * copies carry `entry`, which is how the loader below tells the two
	 * generations apart — `wpe_auth_core_register()` itself may belong to a
	 * legacy copy, so the key is added here rather than in the function.
	 */
	foreach ( $GLOBALS['wpe_auth_core_registered'] as $wpe_auth_core_index => $wpe_auth_core_copy ) {
		if ( isset( $wpe_auth_core_copy['path'] ) && $wpe_auth_core_copy['path'] === $wpe_auth_core_loader_dir ) {
			$GLOBALS['wpe_auth_core_registered'][ $wpe_auth_core_index ]['entry'] = $wpe_auth_core_loader_dir . '/auth.php';
		}
	}

	unset( $wpe_auth_core_index, $wpe_auth_core_copy );
}

unset( $wpe_auth_core_loader_dir, $wpe_auth_core_loader_version );

/*
 * Only the first loader to run hooks plugins_loaded. The callback sorts
 * all registered copies by version and requires the highest one.
 */
if ( ! function_exists( 'wpe_auth_core_load_highest' ) ) {

	/**
	 * Load the highest-versioned copy of WPE Auth Core.
	 *
	 * Composer-generation copies are preferred over pre-Composer ones even when
	 * a legacy copy claims a higher version: this package is an API superset
	 * (`src/legacy-aliases.php` maps every legacy class name onto its namespaced
	 * replacement), whereas a legacy copy provides no `WPE\AI\Auth\*` classes and
	 * would fatal every current consumer.
	 *
	 * @return void
	 */
	function wpe_auth_core_load_highest() {
		if ( empty( $GLOBALS['wpe_auth_core_registered'] ) ) {
			return;
		}

		usort(
			$GLOBALS['wpe_auth_core_registered'],
			function ( $a, $b ) {
				$a_version = isset( $a['version'] ) ? (string) $a['version'] : '';
				$b_version = isset( $b['version'] ) ? (string) $b['version'] : '';

				return version_compare( $b_version, $a_version );
			}
		);

		$preferred = array();
		$legacy    = array();

		foreach ( $GLOBALS['wpe_auth_core_registered'] as $copy ) {
			if ( ! is_array( $copy ) ) {
				continue;
			}

			if ( isset( $copy['entry'] ) ) {
				$preferred[] = $copy;
			} else {
				$legacy[] = $copy;
			}
		}

		/*
		 * Walk candidates in order and load the first one that resolves. A copy
		 * whose entry file is missing is skipped rather than required, so a
		 * renamed or half-deployed library degrades to "not loaded" instead of a
		 * fatal on every request.
		 */
		foreach ( array_merge( $preferred, $legacy ) as $copy ) {
			$entry = wpe_auth_core_resolve_entry( $copy );

			if ( null !== $entry ) {
				require_once $entry;

				return;
			}
		}
	}

	add_action( 'plugins_loaded', 'wpe_auth_core_load_highest', -999 );
}
