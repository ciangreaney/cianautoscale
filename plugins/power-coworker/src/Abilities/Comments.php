<?php
/**
 * Comment listing and moderation abilities.
 *
 * Registers two abilities: a read-only listing of the site's comments — the
 * moderation queue included — and one gated moderation ability that approves,
 * unapproves, spams, unspams, trashes or untrashes named comments. Together
 * they let a conversation move from "do I have spam waiting?" to clearing it,
 * without ever exceeding what the signed-in WordPress user could already do on
 * the Comments screen in wp-admin.
 *
 * Both proxy the core `/wp/v2/comments` controller rather than calling
 * `wp_set_comment_status()` / `wp_spam_comment()` / `wp_trash_comment()`
 * directly. That keeps core's own per-comment `edit_comment` check on the
 * dispatch path — `permission_callback` is the outer gate, not the only one —
 * and keeps the moderation hooks (comment cache invalidation, Akismet's spam
 * training, the trash status meta trash restores from) firing exactly as they
 * do in wp-admin. Trashing goes through the same `status` mechanism as the rest
 * for the same reason, rather than DELETE.
 *
 * Moderation is collapsed into a single `manage-comments` tool with a required
 * `action` enum, per the read/manage convention in docs/abilities.md: six
 * separate write abilities would cost six tool slots against the declaration
 * budget (`SEARCH_THRESHOLD` / `AGENT_MAX_TOOLS` in src-app/abilities.js) and
 * buy nothing, because every one of them is gated behind the same approval
 * prompt anyway.
 *
 * @package Power_Coworker
 */

declare( strict_types = 1 );

namespace WPE\AI\Coworker\Abilities;

use WPE\AI\Coworker\AbstractAbilityGroup;

defined( 'ABSPATH' ) || exit;

/**
 * Class Comments
 *
 * Provides comment listing and moderation abilities.
 */
class Comments extends AbstractAbilityGroup {

	/**
	 * Ability category these abilities register under.
	 *
	 * @var string
	 */
	const CATEGORY = 'wordpress-content';

	/**
	 * Core REST collection these abilities proxy.
	 *
	 * @var string
	 */
	const ENDPOINT = '/wp/v2/comments';

	/**
	 * Fully-qualified id of the listing ability.
	 *
	 * @var string
	 */
	const ABILITY_LIST = 'power-coworker/list-comments';

	/**
	 * Fully-qualified id of the moderation ability.
	 *
	 * @var string
	 */
	const ABILITY_MANAGE = 'power-coworker/manage-comments';

	/**
	 * Capability required to list comments.
	 *
	 * Matches core: `WP_REST_Comments_Controller::get_items_permissions_check()`
	 * refuses the `status`, `type`, `author` and `context` parameters to a
	 * caller without `edit_posts`, so a caller who lacks it could only ever see
	 * already-approved comments — not the moderation queue this ability exists
	 * to surface.
	 *
	 * @var string
	 */
	const CAP_LIST = 'edit_posts';

	/**
	 * Site-wide capability that always grants the moderation ability.
	 *
	 * Authors typically lack this and instead hold `edit_comment` on comments
	 * on their own posts; `can_moderate_comments()` accepts either. Core still
	 * re-checks `edit_comment` per comment on dispatch.
	 *
	 * @var string
	 */
	const CAP_MODERATE = 'moderate_comments';

	/**
	 * Collection query keys forwarded to `/wp/v2/comments`.
	 *
	 * An allow-list rather than a passthrough: extra keys (context, author,
	 * author_email) must not leak through to the controller.
	 *
	 * @var string[]
	 */
	const LIST_QUERY_KEYS = array( 'page', 'per_page', 'search', 'status', 'post', 'parent', 'type', 'orderby', 'order' );

	/**
	 * Fields returned per comment when the caller passes no `_fields`.
	 *
	 * Deliberately omits `author_avatar_urls` (four URLs per comment, never
	 * read by an agent), `author_url`, `author_user_agent` and the HAL link set.
	 * `content` is kept: unlike a post body a comment body is short, and it is
	 * the thing a caller triaging spam actually has to read.
	 *
	 * @var string[]
	 */
	const DEFAULT_FIELDS = array( 'id', 'post', 'parent', 'author_name', 'date', 'status', 'type', 'link', 'content' );

	/**
	 * Most comments one `manage-comments` call may act on.
	 *
	 * Bulk moderation is a single approval prompt covering every id in the call,
	 * so the cap is what a user can reasonably review in one prompt — and it
	 * bounds the REST dispatches a single tool call can make.
	 *
	 * @var int
	 */
	const MAX_IDS = 50;

	/**
	 * The moderation actions, and how each maps onto the REST `status` field.
	 *
	 * - `status`  — the value PATCHed to `/wp/v2/comments/<id>`.
	 * - `ends_at` — the REST GET `status` (see `WP_REST_Comments_Controller::prepare_status_response()`)
	 *   after a successful transition. Pending comments are `hold`, not `unapproved`.
	 *   When the comment already reads that way the call is skipped: core's
	 *   `handle_status_param()` returns false for a status that is already set
	 *   and `update_item()` turns that into a 500 `rest_comment_failed_edit`,
	 *   which is a confusing thing to hand a model for "it was already approved".
	 * - `needs`   — the status a restore action requires the comment to be in
	 *   now. `wp_unspam_comment()` / `wp_untrash_comment()` return false for a
	 *   comment that is not spammed or trashed, which lands in the same 500.
	 * - `outcome` — the machine-readable reason reported when the call is skipped.
	 *
	 * @var array<string, array<string, string|null>>
	 */
	const ACTIONS = array(
		'approve'   => array(
			'status'  => 'approved',
			'ends_at' => 'approved',
			'needs'   => null,
			'outcome' => 'already_approved',
		),
		'unapprove' => array(
			'status'  => 'hold',
			'ends_at' => 'hold',
			'needs'   => null,
			'outcome' => 'already_unapproved',
		),
		'spam'      => array(
			'status'  => 'spam',
			'ends_at' => 'spam',
			'needs'   => null,
			'outcome' => 'already_spam',
		),
		'unspam'    => array(
			'status'  => 'unspam',
			'ends_at' => null,
			'needs'   => 'spam',
			'outcome' => 'not_spam',
		),
		'trash'     => array(
			'status'  => 'trash',
			'ends_at' => 'trash',
			'needs'   => null,
			'outcome' => 'already_trashed',
		),
		'untrash'   => array(
			'status'  => 'untrash',
			'ends_at' => null,
			'needs'   => 'trash',
			'outcome' => 'not_trashed',
		),
	);

	/**
	 * Fields fetched for the pre-flight read in front of each moderation call.
	 *
	 * @var string
	 */
	const MODERATION_FIELDS = 'id,post,status,author_name,link';

	/**
	 * Register the listing and moderation abilities.
	 *
	 * @since 0.9.0
	 *
	 * @return void
	 */
	public function register_abilities(): void {
		if ( ! $this->is_abilities_api_available() ) {
			return;
		}

		$this->register_list_ability();
		$this->register_manage_ability();
	}

	/**
	 * Register the read-only listing ability.
	 *
	 * @return void
	 */
	private function register_list_ability(): void {
		$this->register_ability(
			self::ABILITY_LIST,
			array(
				'label'               => __( 'List comments', 'power-coworker' ),
				'description'         => sprintf(
					/* translators: 1: comma-separated default field list, 2: maximum response size in bytes */
					__( 'List comments on this WordPress site, including the moderation queue. total is the exact match count. Results are paginated (default 10 per page, maximum 100): request successive pages until a page returns fewer items than per_page. Use status to choose which queue to read — "hold" for comments awaiting moderation, "spam" for the spam queue, "trash" for trashed comments, "approve" (the default) for published ones, or "all" for every queue at once. Each item is trimmed to %1$s by default; name other fields in _fields when you need them. A response over %2$d bytes is refused rather than truncated: lower per_page or narrow _fields and retry. Pass the returned ids to manage-comments to approve, spam or trash them. Requires the edit_posts capability.', 'power-coworker' ),
					implode( ', ', self::DEFAULT_FIELDS ),
					PostListProjection::MAX_RESPONSE_BYTES
				),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'_fields'  => array(
							'type'        => 'string',
							'description' => sprintf(
								/* translators: %s: comma-separated default field list */
								__( 'Comma-separated list of fields to return for each comment, e.g. "id,status,content". Default: %s. Naming a field here replaces the default entirely, so include everything you want. Add author_email or author_ip only when the task genuinely needs them.', 'power-coworker' ),
								implode( ',', self::DEFAULT_FIELDS )
							),
						),
						'page'     => array(
							'type'        => 'integer',
							'description' => __( 'Which page of results to return (starts at 1). Default 1.', 'power-coworker' ),
						),
						'per_page' => array(
							'type'        => 'integer',
							'description' => __( 'Number of comments per page. Default 10, minimum 1, maximum 100 (values above 100 are rejected). This endpoint is always paginated; iterate the page parameter to read more.', 'power-coworker' ),
						),
						'status'   => array(
							'type'        => 'string',
							'description' => __( 'Which moderation queue to read: "approve" (published comments, the default), "hold" (awaiting moderation), "spam", "trash", or "all" for every queue. Anything other than "approve" requires the edit_posts capability.', 'power-coworker' ),
						),
						'post'     => array(
							'type'        => 'integer',
							'description' => __( 'Only return comments on this post ID. Default: no post filter (comments across the whole site).', 'power-coworker' ),
						),
						'parent'   => array(
							'type'        => 'integer',
							'description' => __( 'Only return replies to this comment ID. Default: no parent filter.', 'power-coworker' ),
						),
						'type'     => array(
							'type'        => 'string',
							'description' => __( 'Comment type: "comment" for reader comments (the default), "pingback", "trackback", or "" for every type. Use the default when triaging reader comments.', 'power-coworker' ),
						),
						'search'   => array(
							'type'        => 'string',
							'description' => __( 'Search string to filter comments by their content. Default: no search filter.', 'power-coworker' ),
						),
						'orderby'  => array(
							'type'        => 'string',
							'description' => __( 'Sort field: date, date_gmt, id, include, post, parent, type. Default: date_gmt.', 'power-coworker' ),
						),
						'order'    => array(
							'type'        => 'string',
							'description' => __( 'Sort direction: asc or desc. Default: desc (newest first).', 'power-coworker' ),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'items'       => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'total'       => array( 'type' => 'integer' ),
						'total_pages' => array( 'type' => 'integer' ),
					),
				),
				'execute_callback'    => array( $this, 'list_comments' ),
				'permission_callback' => static function () {
					return current_user_can( self::CAP_LIST );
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
	 * Register the moderation ability.
	 *
	 * @return void
	 */
	private function register_manage_ability(): void {
		$this->register_ability(
			self::ABILITY_MANAGE,
			array(
				'label'               => __( 'Moderate comments', 'power-coworker' ),
				'description'         => sprintf(
					/* translators: 1: comma-separated list of action names, 2: maximum number of comment ids per call */
					__( 'Moderate comments on this live WordPress site: %1$s. Name the comments by id (from list-comments) in ids; up to %2$d per call, all taking the same action. Every change is visible to site visitors immediately. Approving publishes a comment written by someone else — read it first. spam trains the site\'s spam filter on that comment; unspam reverses it. trash is reversible with untrash, except on a site configured with EMPTY_TRASH_DAYS set to 0, where WordPress deletes a trashed comment outright and there is no undo. A comment already in the requested state is reported as unchanged rather than failing, and each id succeeds or fails independently — read changed_count, unchanged_count, failed_count and the per-comment results. Requires moderate_comments, or edit_comment on every named comment (authors can moderate comments on their own posts). WordPress re-checks edit_comment per comment on dispatch.', 'power-coworker' ),
					implode( ', ', array_keys( self::ACTIONS ) ),
					self::MAX_IDS
				),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'       => 'object',
					'required'   => array( 'action', 'ids' ),
					'properties' => array(
						'action' => array(
							'type'        => 'string',
							'enum'        => array_keys( self::ACTIONS ),
							'description' => __( 'What to do with every comment in ids. "approve" publishes it; "unapprove" returns it to the moderation queue; "spam" marks it as spam and trains the spam filter; "unspam" reverses that; "trash" moves it to the trash; "untrash" restores it. Required.', 'power-coworker' ),
						),
						'ids'    => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'integer' ),
							'description' => sprintf(
								/* translators: %d: maximum number of comment ids per call */
								__( 'Comment IDs to act on, as returned by list-comments. At least one, at most %d. Duplicates are ignored. Required.', 'power-coworker' ),
								self::MAX_IDS
							),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'action'          => array( 'type' => 'string' ),
						'requested_count' => array( 'type' => 'integer' ),
						'changed_count'   => array( 'type' => 'integer' ),
						'unchanged_count' => array( 'type' => 'integer' ),
						'failed_count'    => array( 'type' => 'integer' ),
						'results'         => array(
							'type'  => 'array',
							'items' => array( 'type' => 'object' ),
						),
						'message'         => array( 'type' => 'string' ),
					),
				),
				'execute_callback'    => array( $this, 'manage_comments' ),
				'permission_callback' => array( $this, 'can_moderate_comments' ),
				// Destructive and never idempotent, so the in-chat approval prompt
				// always fires (see requiresConfirmation() in src-app/abilities.js).
				// That includes `approve`, which is not destructive in itself but
				// publishes third-party content on a live site — the one moderation
				// decision a user most wants to make themselves.
				'meta'                => array(
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
					'show_in_rest' => true,
				),
			)
		);
	}

	/**
	 * List comments under the projection rules.
	 *
	 * Resolves the effective `_fields` (the caller's, or the lean comment
	 * default when they gave none) before dispatch so the endpoint never
	 * assembles fields nobody asked for, then shapes the items on the collection
	 * envelope. The shaping — strip the HAL links, refuse an oversized response
	 * rather than truncate it — is shared with the post listings via
	 * {@see PostListProjection}; only the default field set differs.
	 *
	 * @since 0.9.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array{items: array, total: int, total_pages: int}|\WP_Error
	 */
	public function list_comments( $input ) {
		$input  = (array) $input;
		$fields = $this->effective_fields( $input );

		$result = $this->execute_collection_request( self::ENDPOINT, $this->list_params( $input, $fields ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$shaped = ( new PostListProjection() )->shape( $result['items'], $fields );
		if ( is_wp_error( $shaped ) ) {
			return $shaped;
		}

		$result['items'] = $shaped;

		return $result;
	}

	/**
	 * The `_fields` projection to send for this listing.
	 *
	 * An explicit `_fields` from the caller always wins; the lean comment
	 * default only fills in when none was given.
	 *
	 * @param array<string, mixed> $input Raw ability input.
	 * @return string Comma-separated field list, never empty.
	 */
	private function effective_fields( array $input ): string {
		$requested = $input[ PostListProjection::REQUEST_KEY ] ?? '';
		$requested = is_string( $requested ) ? trim( $requested ) : '';

		return '' === $requested ? implode( ',', self::DEFAULT_FIELDS ) : $requested;
	}

	/**
	 * Collection parameters to send to `/wp/v2/comments`.
	 *
	 * @param array<string, mixed> $input  Raw ability input.
	 * @param string               $fields Resolved `_fields` projection.
	 * @return array<string, mixed>
	 */
	private function list_params( array $input, string $fields ): array {
		$params = array( PostListProjection::REQUEST_KEY => $fields );

		foreach ( self::LIST_QUERY_KEYS as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			if ( '' === $input[ $key ] && 'type' !== $key ) {
				continue;
			}
			$params[ $key ] = $input[ $key ];
		}

		return $params;
	}

	/**
	 * Whether the current user may run manage-comments for this input.
	 *
	 * Site-wide `moderate_comments` always grants it (Editors and up). Otherwise
	 * every named id must pass `edit_comment`, which maps to `edit_post` on the
	 * parent — so an Author can moderate comments on their own posts without
	 * holding the site-wide cap. A capability probe with no ids falls through
	 * to `moderate_comments` rather than answering yes blindly.
	 *
	 * @since 0.9.0
	 *
	 * @param mixed $input Ability input, when the Abilities API supplies it.
	 * @return bool
	 */
	public function can_moderate_comments( $input = null ): bool {
		if ( current_user_can( self::CAP_MODERATE ) ) {
			return true;
		}

		$ids = $this->ids_from_input( $input );
		if ( array() === $ids ) {
			return false;
		}

		foreach ( $ids as $id ) {
			if ( ! current_user_can( 'edit_comment', $id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Positive comment IDs from ability input, ignoring unusable values.
	 *
	 * Used by the permission callback, which must not fail the way execute does
	 * when ids are missing — a probe with no arguments is a no, not an error.
	 *
	 * @param mixed $input Raw ability input.
	 * @return int[]
	 */
	private function ids_from_input( $input ): array {
		$input = is_array( $input ) ? $input : (array) $input;

		return $this->collect_ids( $input['ids'] ?? null );
	}

	/**
	 * Positive, de-duplicated comment IDs from a raw ids value.
	 *
	 * @param mixed $raw Bare id or list.
	 * @return int[]
	 */
	private function collect_ids( $raw ): array {
		if ( is_int( $raw ) || is_string( $raw ) ) {
			$raw = array( $raw );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$ids = array();
		foreach ( $raw as $value ) {
			if ( ! is_numeric( $value ) ) {
				continue;
			}

			$id = (int) $value;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * Apply one moderation action to every named comment.
	 *
	 * Each id is independent: one comment the caller may not edit does not stop
	 * the rest, and the outcome per comment is reported so the model can say
	 * exactly what happened rather than guessing from a single boolean.
	 *
	 * @since 0.9.0
	 *
	 * @param mixed $input Input parameters from the model (array or object).
	 * @return array<string, mixed>|\WP_Error Moderation outcome, or WP_Error when the input is unusable.
	 */
	public function manage_comments( $input ) {
		$input = (array) $input;

		$action = $this->normalize_action( $input['action'] ?? null );
		if ( is_wp_error( $action ) ) {
			return $action;
		}

		$ids = $this->normalize_ids( $input['ids'] ?? null );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}

		$results = array();
		$tally   = array(
			'changed'   => 0,
			'unchanged' => 0,
			'failed'    => 0,
		);

		foreach ( $ids as $id ) {
			$result    = $this->apply_action( $action, $id );
			$results[] = $result;

			$outcome = (string) $result['outcome'];
			if ( isset( $tally[ $outcome ] ) ) {
				++$tally[ $outcome ];
			}
		}

		return array(
			'action'          => $action,
			'requested_count' => count( $ids ),
			'changed_count'   => $tally['changed'],
			'unchanged_count' => $tally['unchanged'],
			'failed_count'    => $tally['failed'],
			'results'         => $results,
			'message'         => sprintf(
				/* translators: 1: moderation action, 2: number of comments changed, 3: number already in that state, 4: number that failed, 5: number of comments requested */
				__( 'Action "%1$s": %2$d changed, %3$d already in that state, %4$d failed, of %5$d comments requested.', 'power-coworker' ),
				$action,
				$tally['changed'],
				$tally['unchanged'],
				$tally['failed'],
				count( $ids )
			),
		);
	}

	/**
	 * Apply one moderation action to one comment.
	 *
	 * Reads the comment first: the read enforces core's per-comment permission
	 * check before anything is changed, and it is what lets an already-approved
	 * comment be reported as unchanged instead of failing with the opaque 500
	 * core returns for a status transition that is a no-op.
	 *
	 * @param string $action Validated action name, a key of self::ACTIONS.
	 * @param int    $id     Comment ID.
	 * @return array<string, mixed> Per-comment result.
	 */
	private function apply_action( string $action, int $id ): array {
		$spec = self::ACTIONS[ $action ];

		$before = $this->execute_rest_request(
			'GET',
			self::ENDPOINT,
			array( PostListProjection::REQUEST_KEY => self::MODERATION_FIELDS ),
			$id
		);
		if ( is_wp_error( $before ) ) {
			return $this->failed_result( $id, '', $before );
		}

		$status = $this->status_of( $before );

		$unchanged = $this->unchanged_reason( $spec, $status );
		if ( '' !== $unchanged ) {
			return array(
				'id'              => $id,
				'outcome'         => 'unchanged',
				'reason'          => $unchanged,
				'status'          => $status,
				'previous_status' => $status,
			);
		}

		$after = $this->execute_rest_request(
			'PATCH',
			self::ENDPOINT,
			array(
				'status'                        => $spec['status'],
				PostListProjection::REQUEST_KEY => self::MODERATION_FIELDS,
			),
			$id
		);
		if ( is_wp_error( $after ) ) {
			return $this->failed_result( $id, $status, $after );
		}

		return array(
			'id'              => $id,
			'outcome'         => 'changed',
			'reason'          => $action,
			'status'          => $this->status_of( $after ),
			'previous_status' => $status,
		);
	}

	/**
	 * Why this action would not change the comment, or '' when it would.
	 *
	 * @param array<string, string|null> $spec   The action spec from self::ACTIONS.
	 * @param string                     $status The comment's current status.
	 * @return string Machine-readable reason, or '' when the action should run.
	 */
	private function unchanged_reason( array $spec, string $status ): string {
		if ( null !== $spec['ends_at'] && $spec['ends_at'] === $status ) {
			return (string) $spec['outcome'];
		}

		if ( null !== $spec['needs'] && $spec['needs'] !== $status ) {
			return (string) $spec['outcome'];
		}

		return '';
	}

	/**
	 * Read the `status` field off a decoded comment response.
	 *
	 * @param mixed $comment Decoded REST response for one comment.
	 * @return string Status, or '' when the response carried none.
	 */
	private function status_of( $comment ): string {
		if ( ! is_array( $comment ) || ! isset( $comment['status'] ) || ! is_scalar( $comment['status'] ) ) {
			return '';
		}

		return (string) $comment['status'];
	}

	/**
	 * Build the per-comment result for a failed moderation attempt.
	 *
	 * @param int       $id       Comment ID.
	 * @param string    $previous The comment's status before the attempt, when known.
	 * @param \WP_Error $error    The error the REST proxy returned.
	 * @return array<string, mixed> Per-comment result.
	 */
	private function failed_result( int $id, string $previous, \WP_Error $error ): array {
		return array(
			'id'              => $id,
			'outcome'         => 'failed',
			'reason'          => $error->get_error_code(),
			'message'         => $error->get_error_message(),
			'status'          => $previous,
			'previous_status' => $previous,
		);
	}

	/**
	 * Validate the requested action against self::ACTIONS.
	 *
	 * The Abilities API validates `enum` before the callback runs, but an
	 * ability may also be invoked directly, and an unrecognised action must not
	 * silently fall through to a no-op.
	 *
	 * @param mixed $raw Raw `action` input.
	 * @return string|\WP_Error Validated action name, or WP_Error.
	 */
	private function normalize_action( $raw ) {
		$action = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';

		if ( isset( self::ACTIONS[ $action ] ) ) {
			return $action;
		}

		return new \WP_Error(
			'comment_action_invalid',
			sprintf(
				/* translators: %s: comma-separated list of valid action names */
				__( 'Unknown moderation action. Use one of: %s.', 'power-coworker' ),
				implode( ', ', array_keys( self::ACTIONS ) )
			),
			array( 'valid_actions' => array_keys( self::ACTIONS ) )
		);
	}

	/**
	 * Normalize the requested comment IDs.
	 *
	 * Accepts a bare id as well as a list: a model that has one comment in hand
	 * routinely sends `ids: 42`, and rejecting that teaches it nothing useful.
	 *
	 * @param mixed $raw Raw `ids` input.
	 * @return int[]|\WP_Error De-duplicated positive IDs, or WP_Error.
	 */
	private function normalize_ids( $raw ) {
		$ids = $this->collect_ids( $raw );

		if ( array() === $ids ) {
			return $this->ids_required_error();
		}

		if ( count( $ids ) > self::MAX_IDS ) {
			return new \WP_Error(
				'comment_ids_too_many',
				sprintf(
					/* translators: 1: number of comment ids supplied, 2: maximum number of comment ids per call */
					__( '%1$d comments were named but at most %2$d can be moderated in one call. Split them across several calls.', 'power-coworker' ),
					count( $ids ),
					self::MAX_IDS
				),
				array(
					'ids_supplied' => count( $ids ),
					'max_ids'      => self::MAX_IDS,
				)
			);
		}

		return $ids;
	}

	/**
	 * The missing-ids error, written so the model can recover from it.
	 *
	 * @return \WP_Error
	 */
	private function ids_required_error(): \WP_Error {
		return new \WP_Error(
			'comment_ids_required',
			__( 'No comments were named. Pass ids as a list of comment IDs, for example [12, 34]. Use list-comments to find them.', 'power-coworker' ),
			array( 'max_ids' => self::MAX_IDS )
		);
	}
}
