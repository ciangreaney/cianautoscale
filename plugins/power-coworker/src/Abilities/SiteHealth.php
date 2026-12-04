<?php
/**
 * WordPress Site Health status for WP Agent.
 *
 * The Site Health Status screen is how a site owner sees whether WordPress
 * considers the install healthy: PHP and WordPress versions, HTTPS, loopbacks,
 * and the rest of the checks plugins can register. This group exposes that
 * snapshot as one read-only ability so an agent can report issues without
 * scraping wp-admin.
 *
 * The Info tab (WP_Debug_Data) is not included — environment context belongs
 * to power-coworker/get-site-info.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

use WPE\AI\Coworker\AbstractAbilityGroup;

defined( 'ABSPATH' ) || exit;

/**
 * Class SiteHealth
 *
 * Provides the get-site-health ability: WordPress Site Health status checks.
 */
class SiteHealth extends AbstractAbilityGroup {

	/**
	 * Ability name registered with the Abilities API.
	 *
	 * @var string
	 */
	const ABILITY_ID = 'power-coworker/get-site-health';

	/**
	 * Ability category — shared with the plugin administration abilities.
	 *
	 * @var string
	 */
	const CATEGORY = 'site-administration';

	/**
	 * Capability WordPress uses for Tools → Site Health.
	 *
	 * On a single site this maps to install_plugins; on a network, to
	 * manage_network. An Editor is refused, matching wp-admin.
	 *
	 * @var string
	 */
	const CAPABILITY = 'view_site_health_checks';

	/**
	 * Site Health status when a check passed.
	 *
	 * @var string
	 */
	const STATUS_GOOD = 'good';

	/**
	 * Site Health status when a check recommends a change.
	 *
	 * @var string
	 */
	const STATUS_RECOMMENDED = 'recommended';

	/**
	 * Site Health status when a check found a problem.
	 *
	 * @var string
	 */
	const STATUS_CRITICAL = 'critical';

	/**
	 * Direct tests run in-process on the Site Health screen.
	 *
	 * @var string
	 */
	const GROUP_DIRECT = 'direct';

	/**
	 * Async tests the Site Health screen fetches over REST; we run their
	 * async_direct_test callables (or get_test_* methods) in-process instead.
	 *
	 * @var string
	 */
	const GROUP_ASYNC = 'async';

	/**
	 * Sort order so problems are listed before passing checks.
	 *
	 * @var array<string, int>
	 */
	const STATUS_SORT = array(
		self::STATUS_CRITICAL    => 0,
		self::STATUS_RECOMMENDED => 1,
		self::STATUS_GOOD        => 2,
	);

	/**
	 * Register the Site Health status ability.
	 *
	 * @since 0.6.0
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! $this->is_abilities_api_available() ) {
			return;
		}

		$this->register_ability(
			self::ABILITY_ID,
			array(
				'label'               => __( 'Get site health', 'power-coworker' ),
				'description'         => __( 'Return this site\'s WordPress Site Health status checks: each test\'s status (good, recommended, or critical), label, category badge, and a plain-text description of what it found. Takes no arguments. counts summarises how many tests landed in each status so you can quote the totals directly. Tests are ordered critical first, then recommended, then good — read from the top to see what needs attention. This is the same Status tab as Tools → Site Health in wp-admin, including checks other plugins register. It does not include the Site Health Info dump; use power-coworker/get-site-info for environment versions and the active theme/plugins. Requires the view_site_health_checks capability.', 'power-coworker' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => (object) array(),
					// No-argument ability: it is readonly/idempotent, so the
					// Abilities API runs it over GET with no `input` query param,
					// which arrives as null. Without a default, core validates null
					// against `type: object` and fails. See src/ServerAbilities.php.
					'default'    => (object) array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'counts' => array( 'type' => 'object' ),
						'tests'  => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
					),
				),
				'execute_callback'    => array( $this, 'get_site_health' ),
				'permission_callback' => static function () {
					return current_user_can( self::CAPABILITY );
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
	 * Run every Site Health status check and return a compact snapshot.
	 *
	 * @since 0.6.0
	 *
	 * @return array{counts: array<string, int>, tests: array<int, array<string, string>>}|\WP_Error
	 */
	public function get_site_health() {
		$health = $this->load_site_health();
		if ( is_wp_error( $health ) ) {
			return $health;
		}

		$catalog = \WP_Site_Health::get_tests();
		$rows    = array_merge(
			$this->run_group( $health, $this->group_tests( $catalog, self::GROUP_DIRECT ), self::GROUP_DIRECT ),
			$this->run_group( $health, $this->group_tests( $catalog, self::GROUP_ASYNC ), self::GROUP_ASYNC )
		);

		usort( $rows, array( $this, 'compare_rows' ) );

		return array(
			'counts' => $this->count_statuses( $rows ),
			'tests'  => $rows,
		);
	}

	/**
	 * Load WP_Site_Health after bootstrapping the wp-admin APIs its tests call.
	 *
	 * @return \WP_Site_Health|\WP_Error
	 */
	private function load_site_health() {
		$this->load_admin_includes();

		if ( ! class_exists( \WP_Site_Health::class, false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-site-health.php';
		}

		if ( ! class_exists( \WP_Site_Health::class ) ) {
			return new \WP_Error(
				'site_health_unavailable',
				__( 'WordPress Site Health is not available on this site.', 'power-coworker' )
			);
		}

		return \WP_Site_Health::get_instance();
	}

	/**
	 * Load wp-admin includes the Site Health tests depend on.
	 *
	 * Ability execution is a REST request, not wp-admin, so functions such as
	 * get_core_updates() are undefined until we bootstrap them. This is the
	 * same include WP_Site_Health::wp_cron_scheduled_check() uses for cron.
	 *
	 * @return void
	 */
	private function load_admin_includes(): void {
		if ( function_exists( 'get_core_updates' ) ) {
			return;
		}

		require_once ABSPATH . 'wp-admin/includes/admin.php';
	}

	/**
	 * Tests in one group of the get_tests() catalog.
	 *
	 * @param array<string, mixed> $catalog Direct and async test groups.
	 * @param string               $group   GROUP_DIRECT or GROUP_ASYNC.
	 * @return array<string, array<string, mixed>>
	 */
	private function group_tests( array $catalog, string $group ): array {
		$tests = $catalog[ $group ] ?? array();
		if ( ! is_array( $tests ) ) {
			return array();
		}

		$out = array();
		foreach ( $tests as $id => $test ) {
			if ( is_array( $test ) ) {
				$out[ (string) $id ] = $test;
			}
		}

		return $out;
	}

	/**
	 * Run every test in a group, skipping entries marked skip.
	 *
	 * @param \WP_Site_Health                     $health Site Health instance.
	 * @param array<string, array<string, mixed>> $tests  Test definitions.
	 * @param string                              $group  GROUP_DIRECT or GROUP_ASYNC.
	 * @return array<int, array<string, string>>
	 */
	private function run_group( \WP_Site_Health $health, array $tests, string $group ): array {
		$rows = array();
		foreach ( $tests as $id => $test ) {
			if ( ! empty( $test['skip'] ) ) {
				continue;
			}

			$row = $this->run_one( $health, $id, $test, $group );
			if ( null !== $row ) {
				$rows[] = $row;
			}
		}

		return $rows;
	}

	/**
	 * Run one test, isolating a throw so the rest of the snapshot still returns.
	 *
	 * @param \WP_Site_Health      $health Site Health instance.
	 * @param string               $id     Catalog key.
	 * @param array<string, mixed> $test   Test definition.
	 * @param string               $group  GROUP_DIRECT or GROUP_ASYNC.
	 * @return array<string, string>|null
	 */
	private function run_one( \WP_Site_Health $health, string $id, array $test, string $group ): ?array {
		$callback = $this->resolve_callback( $health, $id, $test, $group );
		if ( null === $callback ) {
			return null;
		}

		try {
			$raw = apply_filters( 'site_status_test_result', $callback() );
		} catch ( \Throwable $e ) {
			return $this->failed_row( $id, $e->getMessage() );
		}

		if ( ! is_array( $raw ) ) {
			return $this->failed_row(
				$id,
				__( 'The test did not return a result.', 'power-coworker' )
			);
		}

		return $this->normalize_result( $id, $raw );
	}

	/**
	 * Resolve the callable WordPress would run for this catalog entry.
	 *
	 * Direct tests name a get_test_* method (or supply a callable). Async tests
	 * prefer async_direct_test, then the same get_test_* lookup — including
	 * when `test` is a REST URL, as authorization_header is.
	 *
	 * The string `php_version` is a PHP function, so callables on `test` are
	 * tried only after the get_test_* method, matching WP_Site_Health.
	 *
	 * @param \WP_Site_Health      $health Site Health instance.
	 * @param string               $id     Catalog key.
	 * @param array<string, mixed> $test   Test definition.
	 * @param string               $group  GROUP_DIRECT or GROUP_ASYNC.
	 * @return callable|null
	 */
	private function resolve_callback( \WP_Site_Health $health, string $id, array $test, string $group ): ?callable {
		if ( self::GROUP_ASYNC === $group && isset( $test['async_direct_test'] ) && is_callable( $test['async_direct_test'] ) ) {
			return $test['async_direct_test'];
		}

		if ( isset( $test['test'] ) && is_string( $test['test'] ) ) {
			$method = $this->test_method( $test['test'] );
			if ( '' !== $method && is_callable( array( $health, $method ) ) ) {
				return array( $health, $method );
			}
		}

		$method = $this->test_method( $id );
		if ( '' !== $method && is_callable( array( $health, $method ) ) ) {
			return array( $health, $method );
		}

		if ( isset( $test['test'] ) && is_callable( $test['test'] ) ) {
			return $test['test'];
		}

		return null;
	}

	/**
	 * Site Health method name for a catalog suffix, or empty when unsafe.
	 *
	 * @param string $suffix Test id or `test` string (e.g. php_version).
	 * @return string
	 */
	private function test_method( string $suffix ): string {
		$suffix = strtolower( $suffix );
		$suffix = preg_replace( '/[^a-z0-9_]/', '', $suffix );
		if ( ! is_string( $suffix ) || '' === $suffix ) {
			return '';
		}

		return 'get_test_' . $suffix;
	}

	/**
	 * Flatten a core Site Health result into the ability payload row.
	 *
	 * @param string               $id     Catalog key, used when the result omits `test`.
	 * @param array<string, mixed> $result Raw test result.
	 * @return array<string, string>
	 */
	private function normalize_result( string $id, array $result ): array {
		$status = isset( $result['status'] ) && is_string( $result['status'] )
			? $result['status']
			: self::STATUS_GOOD;
		if ( ! isset( self::STATUS_SORT[ $status ] ) ) {
			$status = self::STATUS_GOOD;
		}

		$test = $id;
		if ( isset( $result['test'] ) && is_string( $result['test'] ) && '' !== $result['test'] ) {
			$test = $result['test'];
		}

		$badge = '';
		if ( isset( $result['badge']['label'] ) && is_scalar( $result['badge']['label'] ) ) {
			$badge = $this->plain_text( (string) $result['badge']['label'] );
		}

		return array(
			'test'        => $this->plain_text( $test ),
			'status'      => $status,
			'label'       => $this->plain_text( isset( $result['label'] ) && is_scalar( $result['label'] ) ? (string) $result['label'] : '' ),
			'badge'       => $badge,
			'description' => $this->plain_text( isset( $result['description'] ) && is_scalar( $result['description'] ) ? (string) $result['description'] : '' ),
			'actions'     => $this->plain_text( isset( $result['actions'] ) && is_scalar( $result['actions'] ) ? (string) $result['actions'] : '' ),
		);
	}

	/**
	 * Row recorded when a check throws or returns a non-array.
	 *
	 * @param string $id      Catalog key.
	 * @param string $message Failure detail, stripped of markup.
	 * @return array<string, string>
	 */
	private function failed_row( string $id, string $message ): array {
		return array(
			'test'        => $id,
			'status'      => self::STATUS_CRITICAL,
			'label'       => __( 'Site Health test failed', 'power-coworker' ),
			'badge'       => '',
			'description' => $this->plain_text( $message ),
			'actions'     => '',
		);
	}

	/**
	 * Strip markup and collapse whitespace so the model sees prose, not HTML.
	 *
	 * @param string $value Raw Site Health string (often HTML).
	 * @return string
	 */
	private function plain_text( string $value ): string {
		$text      = wp_strip_all_tags( $value, true );
		$text      = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$collapsed = preg_replace( '/\s+/', ' ', $text );

		return trim( is_string( $collapsed ) ? $collapsed : $text );
	}

	/**
	 * Totals per status, including zeros.
	 *
	 * @param array<int, array<string, string>> $rows Normalized test rows.
	 * @return array<string, int>
	 */
	private function count_statuses( array $rows ): array {
		$counts = array(
			self::STATUS_GOOD        => 0,
			self::STATUS_RECOMMENDED => 0,
			self::STATUS_CRITICAL    => 0,
		);
		foreach ( $rows as $row ) {
			++$counts[ $row['status'] ];
		}

		return $counts;
	}

	/**
	 * Sort rows critical first, then recommended, then good.
	 *
	 * @param array<string, string> $left  Row.
	 * @param array<string, string> $right Row.
	 * @return int
	 */
	private function compare_rows( array $left, array $right ): int {
		$left_order  = self::STATUS_SORT[ $left['status'] ] ?? self::STATUS_SORT[ self::STATUS_GOOD ];
		$right_order = self::STATUS_SORT[ $right['status'] ] ?? self::STATUS_SORT[ self::STATUS_GOOD ];

		return $left_order <=> $right_order;
	}
}
