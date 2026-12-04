<?php
/**
 * Agents library entry point.
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

defined( 'ABSPATH' ) || exit;

/**
 * Lazily-constructed accessor for the library's components.
 *
 * Unlike KB Sync's orchestrator, this library registers no hooks: it is a
 * passive CRUD client. The singleton exists only to hand out a shared
 * {@see AgentManager} (and its underlying {@see RestClient}) so consumers and
 * the global helper functions resolve the same instances without rebuilding the
 * dependency graph.
 *
 * @since 0.1.0
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * REST client.
	 *
	 * @var RestClient|null
	 */
	private $rest_client = null;

	/**
	 * Agent manager.
	 *
	 * @var AgentManager|null
	 */
	private $agents = null;

	/**
	 * Session manager.
	 *
	 * @var SessionManager|null
	 */
	private $sessions = null;

	/**
	 * Catalog manager.
	 *
	 * @var CatalogManager|null
	 */
	private $catalog = null;

	/**
	 * Site manager.
	 *
	 * @var SiteManager|null
	 */
	private $sites = null;

	/**
	 * Constructor — private to enforce the singleton.
	 */
	private function __construct() {}

	/**
	 * Returns the singleton instance.
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * REST client accessor.
	 *
	 * @return RestClient
	 */
	public function rest_client(): RestClient {
		if ( null === $this->rest_client ) {
			$this->rest_client = new RestClient();
		}

		return $this->rest_client;
	}

	/**
	 * Agent manager accessor.
	 *
	 * @return AgentManager
	 */
	public function agents(): AgentManager {
		if ( null === $this->agents ) {
			$this->agents = new AgentManager( $this->rest_client() );
		}

		return $this->agents;
	}

	/**
	 * Session manager accessor (sessions, events, browser session tokens).
	 *
	 * @return SessionManager
	 */
	public function sessions(): SessionManager {
		if ( null === $this->sessions ) {
			$this->sessions = new SessionManager( $this->rest_client() );
		}

		return $this->sessions;
	}

	/**
	 * Catalog manager accessor (models, knowledge base collections).
	 *
	 * @return CatalogManager
	 */
	public function catalog(): CatalogManager {
		if ( null === $this->catalog ) {
			$this->catalog = new CatalogManager( $this->rest_client() );
		}

		return $this->catalog;
	}

	/**
	 * Site manager accessor (site record / project_id lookup).
	 *
	 * @return SiteManager
	 */
	public function sites(): SiteManager {
		if ( null === $this->sites ) {
			$this->sites = new SiteManager( $this->rest_client() );
		}

		return $this->sites;
	}
}
