<?php
/**
 * Registration flow handler for WPE Auth Core.
 *
 * Drives the off-platform PKCE + Dynamic Client Registration sequence
 * against oauth-ext, then notifies the WP Engine registration service
 * site catalog so the site appears in the developer console.
 *
 * @package WPE\AI\Auth
 */

namespace WPE\AI\Auth;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Class Register
 *
 * Orchestrates the four-step connect sequence:
 *   1. Exchange the PKCE auth code for a bootstrap access token.
 *   2. Generate (or reuse) an Ed25519 keypair and register a new client via DCR.
 *   3. Mint the first client_credentials access token.
 *   4. POST /sites against the registration service site catalog.
 */
class Register {

	/**
	 * Reuse a stashed token while it's still under this many seconds old.
	 * oauth-ext tokens are ~60s; 20s of grace covers an HTTP hop + clock skew.
	 *
	 * @var int
	 */
	const PENDING_TOKEN_FRESH_SECONDS = 40;

	/**
	 * Cached client_name for this request, so register_dcr_client and
	 * notify_catalog send identical values.
	 *
	 * @var string|null
	 */
	private $client_name = null;

	/**
	 * Crypto component for keypair and assertion operations.
	 *
	 * @var Crypto
	 */
	private $crypto;

	/**
	 * HTTP client for registration API calls.
	 *
	 * @var Client
	 */
	private $client;

	/**
	 * Discovery client for resolving oauth-ext endpoints.
	 *
	 * @var Discovery
	 */
	private $discovery;

	/**
	 * Constructor.
	 *
	 * @param Crypto    $crypto    Crypto component instance.
	 * @param Client    $client    HTTP client instance.
	 * @param Discovery $discovery Discovery client instance.
	 */
	public function __construct( Crypto $crypto, Client $client, Discovery $discovery ) {
		$this->crypto    = $crypto;
		$this->client    = $client;
		$this->discovery = $discovery;
	}

	/**
	 * No-op kept for backwards compatibility with callers expecting an
	 * init_hooks() entry point on the registration component.
	 *
	 * The PKCE callback is owned by Connect.
	 *
	 * @return void
	 */
	public function init_hooks() {
	}

	/**
	 * Run PKCE+DCR and stash derived state in the pending-connect transient.
	 * Deliberately writes nothing to wp_options — an abandoned connect must
	 * self-clean by TTL. Caller is responsible for redirecting to the picker;
	 * finalize_with_project() commits the result.
	 *
	 * @param string $code         Authorization code from the oauth-ext callback.
	 * @param string $verifier     PKCE code verifier matching the authorize request.
	 * @param string $redirect_uri Same redirect_uri that was sent on /authorize.
	 *
	 * @return true|WP_Error True on success, WP_Error on any failure.
	 */
	public function complete_oauth_handshake( string $code, string $verifier, string $redirect_uri ) {
		$bootstrap_token = $this->exchange_bootstrap_token( $code, $verifier, $redirect_uri );

		if ( is_wp_error( $bootstrap_token ) ) {
			return $bootstrap_token;
		}

		$keypair = $this->crypto->generate_keypair();

		if ( is_wp_error( $keypair ) ) {
			return $keypair;
		}

		$encrypted_private = Crypto::encrypt_private_key( $keypair['private_key'] );

		if ( is_wp_error( $encrypted_private ) ) {
			return $encrypted_private;
		}

		$jwk = $this->crypto->public_key_to_jwk( $keypair['public_key'] );

		if ( is_wp_error( $jwk ) ) {
			return $jwk;
		}

		$registered = $this->register_dcr_client( $bootstrap_token, $jwk );

		if ( is_wp_error( $registered ) ) {
			return $registered;
		}

		$encrypted_rat = '';

		if ( ! empty( $registered['registration_access_token'] ) && is_string( $registered['registration_access_token'] ) ) {
			$encrypted_rat_or_err = Crypto::encrypt_private_key( $registered['registration_access_token'] );

			if ( is_wp_error( $encrypted_rat_or_err ) ) {
				return $encrypted_rat_or_err;
			}

			$encrypted_rat = $encrypted_rat_or_err;
		}

		// Prove the DCR client can mint, and stash the token so the picker
		// render right after this redirect can skip a second round-trip.
		$sanity = $this->mint_pending_token( (string) $registered['client_id'], $jwk['kid'], $keypair['private_key'] );

		if ( is_wp_error( $sanity ) ) {
			return $sanity;
		}

		// Raw Ed25519 public keys are 32 binary bytes; wpdb's utf8mb4 sanitiser
		// strips them from serialized transient values. Base64 here, decode on promote.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- utf8mb4-safe transient storage, not obfuscation.
		$public_key_b64 = base64_encode( $keypair['public_key'] );

		Core::instance()->pending_connect()->store(
			array(
				'client_id'                           => (string) $registered['client_id'],
				'client_name'                         => $this->client_name(),
				'key_id'                              => (string) $jwk['kid'],
				'encrypted_private_key'               => $encrypted_private,
				'public_key_b64'                      => $public_key_b64,
				'algorithm'                           => $keypair['algorithm'],
				'encrypted_registration_access_token' => $encrypted_rat,
				'registration_client_uri'             => isset( $registered['registration_client_uri'] ) && is_string( $registered['registration_client_uri'] )
					? (string) $registered['registration_client_uri'] : '',
				'access_token'                        => $sanity,
				'token_issued_at'                     => time(),
			)
		);

		return true;
	}

	/**
	 * Return an oauth-ext access token for the pending DCR client, reusing
	 * the stashed one when fresh and minting otherwise.
	 *
	 * @return string|WP_Error Access token on success, WP_Error on failure.
	 */
	public function mint_token_for_pending() {
		$pending = Core::instance()->pending_connect()->load();

		if ( null === $pending ) {
			return new WP_Error(
				'wpe_auth_pending_missing',
				__( 'Your connection session expired. Please try connecting again.', 'wpe-auth-core' )
			);
		}

		if ( $this->pending_token_is_fresh( $pending ) ) {
			return (string) $pending['access_token'];
		}

		$private_key = Crypto::decrypt_private_key( (string) $pending['encrypted_private_key'] );

		if ( '' === $private_key ) {
			return new WP_Error(
				'wpe_auth_pending_key_decrypt_failed',
				__( 'Could not decrypt the pending-connect private key.', 'wpe-auth-core' )
			);
		}

		$token = $this->mint_pending_token(
			(string) $pending['client_id'],
			(string) $pending['key_id'],
			$private_key
		);

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		// Re-storing resets the TTL — intentional, see PendingConnect::TTL.
		$pending['access_token']    = $token;
		$pending['token_issued_at'] = time();
		Core::instance()->pending_connect()->store( $pending );

		return $token;
	}

	/**
	 * Whether the stashed access_token is still inside PENDING_TOKEN_FRESH_SECONDS.
	 *
	 * @param array<string, mixed> $pending Pending payload loaded from the transient.
	 *
	 * @return bool
	 */
	private function pending_token_is_fresh( array $pending ): bool {
		if ( empty( $pending['access_token'] ) || ! is_string( $pending['access_token'] ) ) {
			return false;
		}

		if ( ! isset( $pending['token_issued_at'] ) || ! is_int( $pending['token_issued_at'] ) ) {
			return false;
		}

		return ( time() - (int) $pending['token_issued_at'] ) < self::PENDING_TOKEN_FRESH_SECONDS;
	}

	/**
	 * POST /sites with the picked project_id; on success, promote pending
	 * state to wp_options and clear the transient. On any failure the
	 * pending transient is left intact so the user can retry with a
	 * different project.
	 *
	 * @param string $project_id ai-gateway project ID selected by the user.
	 *
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	public function finalize_with_project( string $project_id ) {
		$pending = Core::instance()->pending_connect()->load();

		if ( null === $pending ) {
			return new WP_Error(
				'wpe_auth_pending_missing',
				__( 'Your connection session expired. Please try connecting again.', 'wpe-auth-core' )
			);
		}

		$access_token = $this->mint_token_for_pending();

		if ( is_wp_error( $access_token ) ) {
			return $access_token;
		}

		$result = $this->client->register_site_with_catalog(
			$access_token,
			Core::canonical_site_url(),
			(string) $pending['client_name'],
			$project_id,
			SiteInfo::collect()
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$project_name = isset( $pending['project_names'][ $project_id ] )
			? (string) $pending['project_names'][ $project_id ]
			: '';

		$site_id = ( isset( $result['site_id'] ) && is_string( $result['site_id'] ) ) ? $result['site_id'] : '';

		$promoted = $this->promote_pending_to_options( $pending, $project_id, $project_name, $site_id );

		if ( is_wp_error( $promoted ) ) {
			// /sites succeeded but the local keypair is now unrecoverable —
			// surface so the picker can prompt a reconnect rather than
			// silently leaving the install half-registered.
			return $promoted;
		}

		$secret = isset( $result['site_hmac_secret'] ) ? $result['site_hmac_secret'] : null;

		if ( is_string( $secret ) && Core::HMAC_SECRET_HEX_LENGTH === strlen( $secret ) && ctype_xdigit( $secret ) ) {
			$encrypted_secret = Crypto::encrypt_hmac_secret( strtolower( $secret ) );

			if ( is_wp_error( $encrypted_secret ) ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for security-relevant event.
				error_log( 'wpe-auth-core: Failed to encrypt site_hmac_secret; not stored. ' . $encrypted_secret->get_error_message() );

				// Same convention as the promote_pending_to_options failure above:
				// /sites already succeeded, so pending_connect is left intact and
				// the picker can prompt a retry rather than reporting success.
				return new WP_Error(
					'wpe_auth_hmac_secret_encryption_failed',
					__( 'Your site could not be fully connected because a required security secret could not be stored. Please try connecting again.', 'wpe-auth-core' )
				);
			} else {
				update_option( 'wpe_auth_site_hmac_secret', $encrypted_secret, false );
			}
		} else {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional logging for missing or invalid security-relevant field.
			error_log( 'wpe-auth-core: Registration response contains no valid site_hmac_secret (missing, non-string, or not 64 hex chars); any existing secret retained. Re-register to provision a new one.' );
		}

		Core::instance()->pending_connect()->clear();

		/**
		 * Fires after a site is fully registered with ai-gateway and a project
		 * is bound. Subscribers can use this to flush any buffered work that
		 * required a valid bearer token (e.g. queued lifecycle events).
		 *
		 * @since 1.5.2
		 *
		 * @param array{
		 *   project_id:   string,
		 *   project_name: string,
		 *   client_id:    string,
		 *   site_id:      string,
		 *   is_new:       bool,
		 * } $payload Registration completion context. site_id is the
		 *            gateway-assigned stable identifier, or '' when the
		 *            catalog response did not include one.
		 */
		do_action(
			'wpe_auth_after_registration',
			array(
				'project_id'   => $project_id,
				'project_name' => $project_name,
				'client_id'    => (string) $pending['client_id'],
				'site_id'      => $site_id,
				'is_new'       => true,
			)
		);

		return true;
	}

	/**
	 * Exchange the PKCE authorization code for a bootstrap access token.
	 *
	 * @param string $code         Authorization code.
	 * @param string $verifier     PKCE verifier.
	 * @param string $redirect_uri Redirect URI from the /authorize call.
	 *
	 * @return string|WP_Error Bootstrap access token, or WP_Error on failure.
	 */
	private function exchange_bootstrap_token( string $code, string $verifier, string $redirect_uri ) {
		$token_endpoint = $this->discovery->token_endpoint();

		if ( is_wp_error( $token_endpoint ) ) {
			return $token_endpoint;
		}

		$response = $this->client->exchange_pkce_code( $token_endpoint, $code, $verifier, $redirect_uri );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['access_token'] ) || ! is_string( $response['access_token'] ) ) {
			return new WP_Error(
				'wpe_auth_pkce_no_token',
				__( 'PKCE token exchange did not return an access token.', 'wpe-auth-core' )
			);
		}

		return $response['access_token'];
	}

	/**
	 * Register a new client at oauth-ext via Dynamic Client Registration.
	 *
	 * @param string                $bootstrap_token Bootstrap access token from PKCE.
	 * @param array<string, string> $jwk             Ed25519 OKP JWK for the new client.
	 *
	 * @return array<string, mixed>|WP_Error DCR response on success, WP_Error on failure.
	 */
	private function register_dcr_client( string $bootstrap_token, array $jwk ) {
		$registration_endpoint = $this->discovery->registration_endpoint();

		if ( is_wp_error( $registration_endpoint ) ) {
			return $registration_endpoint;
		}

		// We deliberately omit redirect_uris and response_types: this client only
		// uses the client_credentials grant, which is a back-channel flow with
		// no redirect. RFC 7591 makes both fields optional, and oauth-ext rejects
		// repeat DCR calls that reuse the same redirect_uri across registrations.
		$body = array(
			'client_name'                => $this->client_name(),
			'token_endpoint_auth_method' => 'private_key_jwt',
			'grant_types'                => array( 'client_credentials' ),
			'jwks'                       => array( 'keys' => array( $jwk ) ),
			'scope'                      => Core::OAUTH_EXT_SCOPE,
		);

		$response = $this->client->register_dcr( $registration_endpoint, $bootstrap_token, $body );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['client_id'] ) ) {
			return new WP_Error(
				'wpe_auth_dcr_no_client_id',
				__( 'Dynamic Client Registration response was missing client_id.', 'wpe-auth-core' )
			);
		}

		return $response;
	}

	/**
	 * Move pending-connect fields into wp_options.
	 *
	 * The `wpe_auth_registered_site_url` option is written as `{url, fingerprint}`
	 * where fingerprint=HMAC-SHA256(url, AUTH_KEY) so copy detection can verify
	 * the URL was not silently rewritten by a search-replace tool.
	 *
	 * @param array<string, mixed> $pending      Pending payload from the transient.
	 * @param string               $project_id   ai-gateway project ID the site was bound to.
	 * @param string               $project_name Human-readable project name for display ('' if unknown).
	 * @param string               $site_id      Gateway-assigned stable site ID ('' when absent from response).
	 *
	 * @return true|WP_Error True on success; WP_Error on decode failure to
	 *                       avoid persisting an empty public_key.
	 */
	private function promote_pending_to_options( array $pending, string $project_id, string $project_name, string $site_id = '' ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reverse of the encoder in complete_oauth_handshake().
		$public_key_raw = base64_decode( (string) $pending['public_key_b64'], true );

		if ( false === $public_key_raw ) {
			return new WP_Error(
				'wpe_auth_pending_pubkey_decode_failed',
				__( 'Failed to decode the pending public key; aborting registration to avoid a half-registered install.', 'wpe-auth-core' )
			);
		}

		update_option( 'wpe_auth_private_key', (string) $pending['encrypted_private_key'], false );
		update_option( 'wpe_auth_public_key', $public_key_raw, false );
		update_option( 'wpe_auth_algorithm', (string) $pending['algorithm'], false );
		update_option( 'wpe_auth_keypair_format_version', Core::KEYPAIR_PLAINTEXT_VERSION, false );

		update_option( 'wpe_auth_client_id', (string) $pending['client_id'], false );
		update_option( 'wpe_auth_key_id', (string) $pending['key_id'], false );
		update_option( 'wpe_auth_registered', true, false );
		delete_option( Heartbeat::OPTION_REVOCATION_REASON );

		// Pin the scope this client was registered for. register_dcr_client()
		// sent OAUTH_EXT_SCOPE, and oauth-ext grants only what the registration
		// record allows, so recording it here keeps every later token request on
		// the value this client can actually be granted.
		update_option( Token::CLIENT_SCOPE_OPTION, Core::OAUTH_EXT_SCOPE, false );

		delete_option( 'wpe_auth_copy_detected' );

		$canonical_url = Core::canonical_site_url();
		update_option(
			'wpe_auth_registered_site_url',
			array(
				'url'         => $canonical_url,
				// HMAC keyed by AUTH_KEY so a naive search-replace copy tool that
				// rewrites the url field cannot also recompute the fingerprint.
				'fingerprint' => Crypto::site_url_fingerprint( $canonical_url ),
			),
			false
		);
		update_option( 'wpe_auth_project_id', $project_id, false );

		// Keep the name option in lockstep with the id: write it when known,
		// otherwise delete any prior value so a stale display label can never
		// linger next to a freshly-bound project (e.g. promotion paths without
		// a picker render, or a re-bind to a different project).
		if ( '' !== $project_name ) {
			update_option( 'wpe_auth_project_name', $project_name, false );
		} else {
			delete_option( 'wpe_auth_project_name' );
		}

		if ( '' !== (string) $pending['encrypted_registration_access_token'] ) {
			update_option( 'wpe_auth_registration_access_token', (string) $pending['encrypted_registration_access_token'], false );
		}

		if ( '' !== (string) $pending['registration_client_uri'] ) {
			update_option( 'wpe_auth_registration_client_uri', (string) $pending['registration_client_uri'], false );
		}

		// Write site_id only when the catalog response included one. Never delete
		// the existing value: the site_id is stable across credential rotation and
		// must survive reconnect flows where the catalog may not repeat it.
		if ( '' !== $site_id ) {
			update_option( 'wpe_auth_site_id', $site_id, false );
		}

		return true;
	}

	/**
	 * Mint a client_credentials token from an in-memory keypair, bypassing
	 * Token::get_token() which gates on wpe_auth_registered=true.
	 *
	 * @param string $client_id   The DCR-assigned client_id.
	 * @param string $key_id      JWK thumbprint for the kid header.
	 * @param string $private_key Raw Ed25519 private key (sodium 64-byte secret).
	 *
	 * @return string|WP_Error Access token on success, WP_Error on failure.
	 */
	private function mint_pending_token( string $client_id, string $key_id, string $private_key ) {
		$token_endpoint = $this->discovery->token_endpoint();

		if ( is_wp_error( $token_endpoint ) ) {
			return $token_endpoint;
		}

		$assertion = $this->crypto->create_assertion(
			$client_id,
			$key_id,
			$private_key,
			$token_endpoint
		);

		if ( is_wp_error( $assertion ) ) {
			return $assertion;
		}

		$response = $this->client->request_oauth_ext_token(
			$token_endpoint,
			$client_id,
			$assertion,
			Core::OAUTH_EXT_RESOURCE,
			Core::OAUTH_EXT_SCOPE
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['access_token'] ) || ! is_string( $response['access_token'] ) ) {
			return new WP_Error(
				'wpe_auth_pending_token_no_access_token',
				__( 'oauth-ext token mint did not return an access_token.', 'wpe-auth-core' )
			);
		}

		return (string) $response['access_token'];
	}

	/**
	 * Human-readable client name registered at oauth-ext and the site catalog.
	 *
	 * Format: "<site_url> (<random>)". The random suffix lets a single site
	 * disconnect and reconnect without colliding on oauth-ext's per-account
	 * client_name uniqueness constraint.
	 *
	 * Cached on the instance so the DCR call and the subsequent /sites
	 * notification send identical values.
	 *
	 * @return string
	 */
	private function client_name(): string {
		if ( null === $this->client_name ) {
			$suffix            = substr( bin2hex( random_bytes( 4 ) ), 0, 6 );
			$this->client_name = sprintf( '%s (%s)', Core::canonical_site_url(), $suffix );
		}

		return $this->client_name;
	}
}
