<?php
/**
 * Services grid for WP Engine Hub settings page.
 *
 * Manages the product catalog and payload for the Overview React app.
 *
 * @package WPE\AI\Power
 */

namespace WPE\AI\Power;

defined( 'ABSPATH' ) || exit;

/**
 * Class ServicesGrid
 *
 * Encapsulates service definitions for the Power Overview page.
 */
class ServicesGrid {

	/**
	 * Catalog slugs first-run always requires, featured or not.
	 *
	 * Mirrors REQUIRED_FIRST_RUN_SLUGS in
	 * admin/src/components/overview/FirstRunPage.tsx — keep the two in step.
	 *
	 * @since 0.15.0
	 *
	 * @var array<int, string>
	 */
	private const REQUIRED_SLUGS = array( 'coworker', 'chatbot' );

	/**
	 * Returns true when a service's runtime requirements are met.
	 *
	 * @since 0.4.0
	 *
	 * @param string $slug Module slug.
	 * @return bool
	 */
	public static function service_available( string $slug ): bool {
		$available = 'wpe-ai-connector' !== $slug || class_exists( 'WordPress\\AiClient\\AiClient' );

		/**
		 * Filters whether a bundled service's runtime requirements are met.
		 *
		 * @since 0.4.0
		 *
		 * @param bool   $available Whether the service can be enabled/used.
		 * @param string $slug      Module slug being checked.
		 */
		return (bool) apply_filters( 'wpe_hub_service_available', $available, $slug );
	}

	/**
	 * DOM id used to deep-link a service card.
	 *
	 * @since 0.5.0
	 *
	 * @param string $slug Service slug.
	 * @return string
	 */
	public static function service_anchor_id( string $slug ): string {
		return 'power-service-' . sanitize_html_class( $slug );
	}

	/**
	 * Return the service catalog as a static method for use outside instances.
	 *
	 * @return array<int, array<string, mixed>> List of service definitions.
	 */
	public static function get_services_catalog(): array {
		return ( new self() )->get_services();
	}

	/**
	 * Get the service card catalog grouped for the Overview page.
	 *
	 * `description` has three rendered lines to work with in a stacked card,
	 * roughly 160 characters. Spend them on what the reader can now do rather
	 * than on how the service works or where it appears: where it lives is the
	 * group subtitle's job, and mechanics belong behind the Learn more link.
	 * Services in the utilities group render as wide rows that clamp to one
	 * line with an ellipsis, so theirs stay to a single short sentence.
	 *
	 * `short_description` is optional and is what the first-run rows and the
	 * wide row cards show instead, falling back to `description` when a service
	 * does not set one. Coworker sets both so Overview can use a longer
	 * operations-focused blurb while first-run keeps the shorter onboarding
	 * line; Chatbot omits `short_description` so both surfaces stay in sync.
	 *
	 * @return array<int, array<string, mixed>> List of service definitions.
	 */
	public function get_services(): array {
		$services = array(
			array(
				'slug'               => 'coworker',
				'name'               => __( 'Coworker', 'power' ),
				'description'        => __( 'AI-powered site operations. Execute simple tasks to complex workflows, conduct deep site audits, and automate routine updates—all with complete control over approvals.', 'power' ),
				'short_description'  => __( 'Get more done without doing it all yourself: ask for a draft, hand over an edit, or get an answer about your site. Nothing changes without your approval.', 'power' ),
				'icon'               => 'bot',
				'group'              => 'operators',
				'first_run_featured' => true,
				'plugin_slug'        => 'power-coworker',
			),
			array(
				'slug'               => 'chatbot',
				'name'               => __( 'Chatbot', 'power' ),
				'description'        => __( 'Visitors get answers from your own content the moment they ask, instead of hunting through your site or leaving. Fewer of those questions reach your inbox.', 'power' ),
				'icon'               => 'message-circle-more',
				'group'              => 'frontend',
				'first_run_featured' => true,
				'plugin_slug'        => 'wpe-ai-chatbot',
			),
			array(
				'slug'        => 'search',
				'name'        => __( 'Search', 'power' ),
				'description' => __( 'Visitors find the right page even when their wording does not match yours, so searches across your published content end in an answer rather than no results.', 'power' ),
				'icon'        => 'search',
				'group'       => 'frontend',
				'coming_soon' => true,
			),
			array(
				'slug'        => 'content-recommendations',
				'name'        => __( 'Content Recommendations', 'power' ),
				'description' => __( 'Readers are offered the next thing worth their time while they are still reading, so they keep going instead of leaving and more of your archive gets read.', 'power' ),
				'icon'        => 'square-chart-gantt',
				'group'       => 'frontend',
				'coming_soon' => true,
			),
			array(
				'slug'        => 'ai-connector',
				'name'        => __( 'AI Connector', 'power' ),
				'description' => __( 'AI models from multiple providers for every plugin and theme on your site.', 'power' ),
				'icon'        => 'git-compare',
				'group'       => 'utilities',
				'plugin_slug' => 'wpe-ai-connector',
				'layout'      => 'horizontal',
			),
		);

		if ( DebugPanel::is_debug_flag_enabled() ) {
			$services[] = array(
				'slug'        => 'labs',
				'name'        => __( 'Labs', 'power' ),
				'description' => __( 'Early previews of features that are still in development.', 'power' ),
				'icon'        => 'flask-conical',
				'group'       => 'utilities',
				'plugin_slug' => 'power-labs',
				'layout'      => 'horizontal',
			);
		}

		return $services;
	}

	/**
	 * Extension plugin slugs the first-run flow walks the visitor through.
	 *
	 * The first-run screen lists every catalog entry flagged
	 * `first_run_featured`; only those that map to an installable extension
	 * plugin have an install/activate action, so only those describe work the
	 * flow can still do.
	 *
	 * REQUIRED_SLUGS mirrors the screen's own REQUIRED_FIRST_RUN_SLUGS: Continue
	 * stays disabled until Coworker and Chatbot are active whether or not they
	 * are featured, so unflagging one must not let this list — and with it the
	 * server-side skip — go soft while the screen would still block.
	 *
	 * The reverse divergence is deliberate: the screen ignores a featured row
	 * that can never reach active (coming soon, or a slug the installer will not
	 * accept), while this list keeps it. That only ever withholds the skip and
	 * shows the flow, which is the safe direction.
	 *
	 * @since 0.15.0
	 *
	 * @return array<int, string> Extension directory slugs, possibly empty.
	 */
	public static function first_run_plugin_slugs(): array {
		$slugs = array();

		foreach ( self::get_services_catalog() as $service ) {
			$slug = isset( $service['slug'] ) ? (string) $service['slug'] : '';
			if ( empty( $service['first_run_featured'] ) && ! in_array( $slug, self::REQUIRED_SLUGS, true ) ) {
				continue;
			}

			$plugin_slug = isset( $service['plugin_slug'] ) ? (string) $service['plugin_slug'] : '';
			if ( '' === $plugin_slug ) {
				continue;
			}

			$slugs[] = $plugin_slug;
		}

		return $slugs;
	}

	/**
	 * Map a catalog icon id to a Lucide component name for ContainedIcon.
	 *
	 * @param string $icon Catalog icon id.
	 * @return string PascalCase Lucide export name.
	 */
	public static function lucide_icon( string $icon ): string {
		$map = array(
			'bot'                 => 'Bot',
			'message-circle-more' => 'MessageCircleMore',
			'search'              => 'Search',
			'square-chart-gantt'  => 'SquareChartGantt',
			'git-compare'         => 'GitCompare',
			'flask-conical'       => 'FlaskConical',
		);

		return $map[ $icon ] ?? 'Bot';
	}

	/**
	 * Build the React-ready services payload for the `powerHub` config blob.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function services_payload(): array {
		$items = array();

		foreach ( $this->get_services() as $service ) {
			$items[] = $this->service_payload_item( $service );
		}

		return $items;
	}

	/**
	 * One React-ready catalog row.
	 *
	 * @param array<string, mixed> $service Catalog definition.
	 * @return array<string, mixed>
	 */
	private function service_payload_item( array $service ): array {
		$coming_soon = ! empty( $service['coming_soon'] );
		$plugin_slug = isset( $service['plugin_slug'] ) ? (string) $service['plugin_slug'] : '';
		$short       = isset( $service['short_description'] ) ? (string) $service['short_description'] : '';

		return array(
			'slug'             => (string) $service['slug'],
			'name'             => (string) $service['name'],
			'description'      => (string) $service['description'],
			'shortDescription' => '' !== $short ? $short : (string) $service['description'],
			'lucideIcon'       => self::lucide_icon( (string) $service['icon'] ),
			'group'            => isset( $service['group'] ) ? (string) $service['group'] : 'frontend',
			'firstRunFeatured' => ! empty( $service['first_run_featured'] ),
			'layout'           => isset( $service['layout'] ) ? (string) $service['layout'] : 'card',
			'pluginSlug'       => $plugin_slug,
			'status'           => $this->service_status( $coming_soon, $plugin_slug ),
			'adminUrl'         => '' !== $plugin_slug ? Extensions::admin_page_url( $plugin_slug ) : '',
			'installable'      => '' !== $plugin_slug && \Power_Base_Installer::is_allowed_slug( $plugin_slug ),
			'comingSoon'       => $coming_soon,
			'learnMoreUrl'     => isset( $service['learn_more_url'] ) ? (string) $service['learn_more_url'] : '',
		);
	}

	/**
	 * Overview status for a catalog row.
	 *
	 * @param bool   $coming_soon Whether the service is not yet installable.
	 * @param string $plugin_slug Extension directory slug, or empty.
	 * @return string
	 */
	private function service_status( bool $coming_soon, string $plugin_slug ): string {
		if ( $coming_soon ) {
			return 'coming_soon';
		}
		if ( '' !== $plugin_slug ) {
			return Extensions::status( $plugin_slug );
		}
		return 'not_installed';
	}
}
