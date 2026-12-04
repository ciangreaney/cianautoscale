<?php
/**
 * PSR-4 autoload + legacy class aliases for WPE Auth Core.
 *
 * Loaded from auth.php (winning copy) and the PHPUnit bootstrap. The prepend
 * autoloader ensures the version-gated copy's src/ wins over a consumer's
 * bundled PSR-4 mapping when multiple plugins ship different versions.
 *
 * @package WPE\AI\Auth
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wpe_auth_core_register_autoload' ) ) {

	/**
	 * Register the winning copy's PSR-4 autoloader and legacy aliases.
	 *
	 * @param string $library_dir Absolute path to the auth library root (contains src/).
	 *
	 * @return void
	 */
	function wpe_auth_core_register_autoload( string $library_dir ): void {
		static $registered_from = null;

		$library_dir = rtrim( $library_dir, '/' );

		if ( null !== $registered_from && $registered_from === $library_dir ) {
			return;
		}

		$registered_from = $library_dir;

		spl_autoload_register(
			static function ( string $class_name ) use ( $library_dir ): void {
				$prefix = 'WPE\\AI\\Auth\\';
				if ( strncmp( $class_name, $prefix, strlen( $prefix ) ) !== 0 ) {
					return;
				}

				$relative = substr( $class_name, strlen( $prefix ) );
				$file     = $library_dir . '/src/' . str_replace( '\\', '/', $relative ) . '.php';

				if ( is_readable( $file ) ) {
					require_once $file;
				}
			},
			true,
			true
		);

		/**
		 * Legacy global name to namespaced FQCN map.
		 *
		 * @var array<string, string>
		 */
		$aliases = array(
			'WpeAuthCore'                 => 'WPE\\AI\\Auth\\Core',
			'WpeAuthCoreCrypto'           => 'WPE\\AI\\Auth\\Crypto',
			'WpeAuthCorePKCE'             => 'WPE\\AI\\Auth\\Pkce',
			'WpeAuthCoreUrlValidator'     => 'WPE\\AI\\Auth\\UrlValidator',
			'WpeAuthCoreDiscovery'        => 'WPE\\AI\\Auth\\Discovery',
			'WpeAuthCoreClient'           => 'WPE\\AI\\Auth\\Client',
			'WpeAuthCoreToken'            => 'WPE\\AI\\Auth\\Token',
			'WpeAuthCoreRegister'         => 'WPE\\AI\\Auth\\Register',
			'WpeAuthCorePendingConnect'   => 'WPE\\AI\\Auth\\PendingConnect',
			'WpeAuthCoreProjectPicker'    => 'WPE\\AI\\Auth\\ProjectPicker',
			'WpeAuthCoreConnect'          => 'WPE\\AI\\Auth\\Connect',
			'WpeAuthCoreLifecycleBuffer'  => 'WPE\\AI\\Auth\\LifecycleBuffer',
			'WpeAuthCoreGatewayJwks'      => 'WPE\\AI\\Auth\\GatewayJwks',
			'WpeAuthCoreGatewayVerify'    => 'WPE\\AI\\Auth\\GatewayVerify',
			'WpeAuthCoreJtiStore'         => 'WPE\\AI\\Auth\\JtiStore',
			'WpeAuthCoreRestRouteMatcher' => 'WPE\\AI\\Auth\\RestRouteMatcher',
			'WpeAuthCoreGatewayVerifier'  => 'WPE\\AI\\Auth\\GatewayVerifier',
			'WpeAuthCoreConsent'          => 'WPE\\AI\\Auth\\Consent',
			'WpeAuthCoreAuditLog'         => 'WPE\\AI\\Auth\\AuditLog',
		);

		foreach ( $aliases as $legacy => $modern ) {
			if ( ! class_exists( $legacy, false ) && class_exists( $modern ) ) {
				class_alias( $modern, $legacy );
			}
		}

		if ( ! class_exists( 'WPE_Auth_Core', false ) && class_exists( 'WPE\\AI\\Auth\\Core' ) ) {
			class_alias( 'WPE\\AI\\Auth\\Core', 'WPE_Auth_Core' );
		}
	}
}
