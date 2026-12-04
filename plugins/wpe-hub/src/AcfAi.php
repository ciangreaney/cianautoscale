<?php
/**
 * Enables ACF AI when Advanced Custom Fields is installed and supported.
 *
 * @package WPE\AI\Power
 */

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Class AcfAi
 *
 * @since 0.16.2
 */
class AcfAi {

	/**
	 * Minimum ACF version that exposes the ACF AI integration.
	 */
	private const MIN_ACF_VERSION = '6.8';

	/**
	 * ACF plugin slugs that Power recognizes.
	 */
	private const SUPPORTED_SLUGS = array(
		'advanced-custom-fields',
		'advanced-custom-fields-pro',
	);

	/**
	 * Register the ACF AI enablement filter when ACF is available.
	 *
	 * @since 0.16.2
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! self::is_available() ) {
			return;
		}

		add_filter( 'acf/settings/enable_acf_ai', '__return_true' );
	}

	/**
	 * Whether Advanced Custom Fields (free or PRO) 6.8+ is active.
	 *
	 * @since 0.16.2
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		if ( ! function_exists( 'acf' ) || ! defined( 'ACF_BASENAME' ) || ! defined( 'ACF_VERSION' ) ) {
			return false;
		}

		$slug = explode( '/', (string) ACF_BASENAME )[0];
		if ( ! in_array( $slug, self::SUPPORTED_SLUGS, true ) ) {
			return false;
		}

		return version_compare( (string) ACF_VERSION, self::MIN_ACF_VERSION, '>=' );
	}
}
