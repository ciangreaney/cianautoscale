<?php
/**
 * Remote fetch and update-payload builders for WpePluginUpdater.
 *
 * @package WpePluginUpdater
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

/**
 * Class WpePluginUpdaterRemote
 *
 * Handles PIS HTTP requests, transient caching, and WordPress update payloads.
 */
class WpePluginUpdaterRemote {

	/**
	 * Fetch PIS info for a slug, using a per-slug transient cache.
	 *
	 * @param string $slug    Plugin slug.
	 * @param string $version Installed plugin version (sent for telemetry).
	 * @return object|null Decoded PIS response, or null on cached/fresh failure.
	 */
	public function fetch_info( string $slug, string $version ): ?object {
		$cache_key = WpePluginUpdater::TRANSIENT_PREFIX . $slug;
		$cached    = get_transient( $cache_key );

		// Cache states: object = success, non-empty string = negative cache
		// (the error code), false = miss.
		if ( is_object( $cached ) ) {
			return $cached;
		}
		if ( is_string( $cached ) && '' !== $cached ) {
			return null;
		}

		$result = $this->fetch_remote( $this->endpoint_url( $slug, $version ) );

		if ( is_object( $result ) ) {
			set_transient( $cache_key, $result, WpePluginUpdater::SUCCESS_TTL_HOURS * HOUR_IN_SECONDS );
			return $result;
		}

		// $result is the error code; store it as the short-TTL negative cache so
		// it both throttles retries and drives the admin notice, then expires.
		set_transient( $cache_key, $result, WpePluginUpdater::ERROR_TTL_HOURS * HOUR_IN_SECONDS );
		return null;
	}

	/**
	 * Fetch and validate the PIS response, decoding the body exactly once.
	 *
	 * @param string $url Endpoint URL.
	 * @return object|string Decoded PIS body on success, or an error code string.
	 */
	public function fetch_remote( string $url ) {
		$response = $this->request( $url );
		if ( is_wp_error( $response ) ) {
			$code = (string) $response->get_error_code();
			return '' !== $code ? $code : 'unknown';
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ) );

		if ( WpePluginUpdater::HTTP_OK !== $status ) {
			return ( is_object( $body ) && ! empty( $body->error_code ) )
				? (string) $body->error_code
				: 'http_' . $status;
		}

		if ( ! is_object( $body ) || ! isset( $body->version, $body->requires_at_least ) ) {
			return 'invalid_response';
		}

		return $body;
	}

	/**
	 * Perform the PIS GET request.
	 *
	 * @param string $url Endpoint URL.
	 * @return array|\WP_Error Response array or error.
	 */
	public function request( string $url ) {
		$timeout = wp_doing_cron() ? WpePluginUpdater::TIMEOUT_CRON : WpePluginUpdater::TIMEOUT_INTERACTIVE;

		return wp_remote_get(
			$url,
			array(
				'timeout'    => $timeout,
				'user-agent' => $this->user_agent(),
			)
		);
	}

	/**
	 * Build the PIS endpoint URL for a slug.
	 *
	 * @param string $slug    Plugin slug.
	 * @param string $version Installed version (telemetry query arg).
	 * @return string
	 */
	public function endpoint_url( string $slug, string $version ): string {
		$url = add_query_arg(
			array( 'version' => $version ),
			WpePluginUpdater::pis_base_url() . rawurlencode( $slug )
		);

		/**
		 * Filters the PIS endpoint URL for a plugin. Lets a site point update
		 * checks at a local stub or staging mirror without editing the library.
		 *
		 * @param string $url     Resolved endpoint URL.
		 * @param string $slug    Plugin slug.
		 * @param string $version Installed plugin version.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- ENDPOINT_FILTER is the prefixed literal 'wpe_plugin_updater_endpoint'.
		return (string) apply_filters( WpePluginUpdater::ENDPOINT_FILTER, $url, $slug, $version );
	}

	/**
	 * User-Agent for PIS requests. Does not depend on other shared libraries.
	 *
	 * @return string
	 */
	public function user_agent(): string {
		return 'WpePluginUpdater/' . WPE_PLUGIN_UPDATER_VERSION . '; ' . get_bloginfo( 'url' );
	}

	/**
	 * Resolve the trusted PIS package download URL for a slug.
	 *
	 * Requires a non-empty download_link in the PIS metadata (confirms the plugin
	 * is published) but returns the PIS ?download redirect endpoint rather than
	 * the raw storage URL.
	 *
	 * @param string $slug Plugin slug.
	 * @param object $info PIS response.
	 * @return string Download URL, or '' when unavailable/untrusted.
	 */
	public function package_url( string $slug, object $info ): string {
		if ( ! isset( $info->download_link ) || '' === trim( (string) $info->download_link ) ) {
			return '';
		}

		$package = WpePluginUpdater::pis_base_url() . rawurlencode( $slug ) . '?download';

		if ( ! WpePluginUpdater::is_allowed_package_url( $package ) ) {
			return '';
		}

		return $package;
	}

	/**
	 * Build the update payload WordPress expects from an `update_plugins_<host>`
	 * filter. WordPress adds `id`/`plugin`, derives `new_version`, and routes to
	 * response vs no_update by comparing against the installed version.
	 *
	 * @param string $slug    Plugin slug.
	 * @param object $info    PIS response.
	 * @param string $package Resolved package URL (may be '').
	 * @return array<string, string>
	 */
	public function build_update( string $slug, object $info, string $package ): array {
		$payload = array(
			'slug'    => $slug,
			'version' => (string) $info->version,
			'url'     => isset( $info->homepage ) ? (string) $info->homepage : 'https://wpengine.com',
		);

		if ( '' !== $package ) {
			$payload['package'] = $package;
		}
		if ( isset( $info->requires_at_least ) ) {
			$payload['requires'] = (string) $info->requires_at_least;
		}
		if ( isset( $info->requires_php ) ) {
			$payload['requires_php'] = (string) $info->requires_php;
		}
		if ( isset( $info->tested_up_to ) ) {
			$payload['tested'] = (string) $info->tested_up_to;
		}

		return $payload;
	}

	/**
	 * Build the "View details" modal object.
	 *
	 * @param string $slug Plugin slug.
	 * @param object $info PIS response.
	 * @return object
	 */
	public function build_details_object( string $slug, object $info ): object {
		$details                = new stdClass();
		$details->name          = isset( $info->name ) ? (string) $info->name : $slug;
		$details->slug          = $slug;
		$details->version       = (string) $info->version;
		$details->author        = isset( $info->author ) ? (string) $info->author : 'WP Engine';
		$details->homepage      = isset( $info->homepage ) ? (string) $info->homepage : 'https://wpengine.com';
		$details->requires      = isset( $info->requires_at_least ) ? (string) $info->requires_at_least : '';
		$details->tested        = isset( $info->tested_up_to ) ? (string) $info->tested_up_to : '';
		$details->requires_php  = isset( $info->requires_php ) ? (string) $info->requires_php : '';
		$details->download_link = $this->package_url( $slug, $info );
		$details->sections      = $this->sanitize_sections(
			isset( $info->sections ) ? (array) $info->sections : array()
		);

		return $details;
	}

	/**
	 * Sanitize PIS readme sections before returning them to plugins_api.
	 *
	 * @param array<string|int, mixed> $sections Raw section map from PIS.
	 * @return array<string, string>
	 */
	public function sanitize_sections( array $sections ): array {
		$sanitized = array();

		foreach ( $sections as $key => $content ) {
			$sanitized[ (string) $key ] = function_exists( 'wp_kses_post' )
				? wp_kses_post( (string) $content )
				: (string) $content;
		}

		return $sanitized;
	}
}
