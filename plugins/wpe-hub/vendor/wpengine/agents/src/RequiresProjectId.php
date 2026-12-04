<?php
/**
 * Shared project_id defaulting for facades over project-scoped gateway endpoints.
 *
 * @package WPE\AI\Agents
 */

declare( strict_types = 1 );

namespace WPE\AI\Agents;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Defaults `project_id` to the site's registered project when the caller
 * didn't supply one explicitly, failing when neither is available. Shared by
 * {@see AgentManager} and {@see SessionManager}, whose list endpoints both
 * require an explicit `project_id`; the site's own project is available via
 * wpe-auth-core once registered.
 *
 * @since 0.2.1
 */
trait RequiresProjectId {

	/**
	 * Default `project_id` onto a field set, resolving it from the site's project when absent.
	 *
	 * @param array<string, mixed> $fields Caller-supplied fields or query params.
	 *
	 * @return array<string, mixed>|WP_Error Fields with project_id set, or WP_Error when unresolved.
	 */
	private function with_required_project_id( array $fields ) { // phpcs:ignore Squiz.Commenting.FunctionComment.MissingReturn -- PHP 7.4 cannot express array|WP_Error as a native union return type.
		if ( '' === trim( (string) ( $fields['project_id'] ?? '' ) ) ) {
			$fields['project_id'] = wpe_auth_get_project_id();
		}

		if ( '' === trim( (string) ( $fields['project_id'] ?? '' ) ) ) {
			return new WP_Error(
				'wpe_agents_missing_project_id',
				__( 'This site has not been bound to a project.', 'wpe-agents' )
			);
		}

		return $fields;
	}
}
