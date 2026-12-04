/**
 * Abilities bridge — a small ES module that connects the classic-script React
 * app to the WordPress 7.0 client-side Abilities API.
 *
 * The abilities packages are script modules, but our app is a classic script,
 * so this hand-authored module (registered via wp_register_script_module, the
 * same pattern as wpe-ai-connector) is the seam:
 *
 *  - it pulls in `@wordpress/core-abilities` (which fetches every server ability
 *    over REST and registers it in the `core/abilities` store; its `ready`
 *    Promise resolves once that's done),
 *  - registers this plugin's own browser-only `navigate` ability, and
 *  - exposes `ready`/`list`/`execute` on `globalThis.powerCoworkerAbilities` for the
 *    classic app (see src-app/abilities.js), announcing readiness via the
 *    `power-coworker-abilities-ready` event.
 *
 * NOTE: this file is NOT processed by @wordpress/scripts — the bare
 * `@wordpress/*` imports are resolved at runtime by WordPress's script-module
 * import map (declared as dependencies in Assets::enqueue_abilities_bridge()).
 */

import {
	registerAbility,
	registerAbilityCategory,
	getAbilities,
	executeAbility,
} from '@wordpress/abilities';

// Must match POPOUT_AUTO_OPEN_KEY in src-app/storageKeys.js. This module is a
// script module served straight to the browser, so it can't import from the app
// bundle — the per-install namespacing in src-app/storageKey.js is mirrored here
// instead. Keep the two derivations in step: a drift means the bridge writes a
// key the popout never reads, and `navigate` silently stops following the user.
const STORAGE_PREFIX = 'powerCoworker';

/**
 * Mirror of `shortHash()` in src-app/storageKey.js (djb2, base36).
 *
 * @param {string} value String to hash.
 * @return {string} A short base36 digest.
 */
function shortHash( value ) {
	const MODULUS = 4294967296; // 2^32 — keeps the digest short and bounded.
	let hash = 5381;
	for ( const char of value ) {
		hash = ( hash * 33 + char.codePointAt( 0 ) ) % MODULUS;
	}
	return hash.toString( 36 );
}

/**
 * Mirror of `storageKey()` in src-app/storageKey.js: namespace a key to this
 * install, so sibling installs on one origin can't read or clobber each other.
 *
 * @param {string} name Logical key name.
 * @return {string} The namespaced key.
 */
function storageKey( name ) {
	const cfg = globalThis.powerCoworker || {};
	const clientId =
		typeof cfg.clientId === 'string' ? cfg.clientId.trim() : '';
	const pageUrl = typeof cfg.pageUrl === 'string' ? cfg.pageUrl : '';
	const namespace = clientId || `u${ shortHash( pageUrl ) }`;
	return `${ STORAGE_PREFIX }:${ namespace }:${ name }`;
}

/**
 * Ask the popout on the next page to open and resume the session. Shared by
 * both `navigate` outcomes — a reload discards the popout just as a navigation
 * does, so they must set the same flag.
 *
 * @return {void}
 */
function setPopoutAutoOpen() {
	try {
		globalThis.localStorage.setItem( storageKey( 'popoutAutoOpen' ), '1' );
	} catch {
		// Storage disabled: navigation still works, popout just won't auto-open.
	}
}

const SERVER_ABILITIES_TIMEOUT_MS = 3000;

/**
 * Wait until the server-registered abilities have loaded into the store.
 *
 * `@wordpress/core-abilities` fetches them on load; when it exports a `ready`
 * promise we await that. It's imported dynamically (and its `ready` export read
 * defensively) so build-to-build differences in that package never hard-fail the
 * bridge — we fall back to polling for a server-registered ability.
 *
 * @return {Promise<boolean>} Whether the complete server catalog is ready.
 */
async function serverAbilitiesReady() {
	try {
		const core = await import( '@wordpress/core-abilities' );
		if ( core && core.ready && typeof core.ready.then === 'function' ) {
			// Bounded: a `ready` that never settles (a failed abilities fetch
			// the package does not surface) must not hang every tool call.
			let timeoutId;
			const ready = await Promise.race( [
				Promise.resolve( core.ready ).then( () => true ),
				new Promise( ( resolve ) => {
					timeoutId = setTimeout(
						() => resolve( false ),
						SERVER_ABILITIES_TIMEOUT_MS
					);
				} ),
			] ).finally( () => clearTimeout( timeoutId ) );
			if ( ready ) {
				return true;
			}
			// The store may have populated just as the exported promise timed
			// out. Verify that once, but never report a partial client-only
			// catalog as complete.
			return ( getAbilities() || [] ).some(
				( ability ) => ability?.meta?.annotations?.serverRegistered
			);
		}
	} catch {
		// core-abilities missing / no `ready` export — fall back to polling.
	}
	const started = Date.now();
	while ( Date.now() - started < SERVER_ABILITIES_TIMEOUT_MS ) {
		const abilities = getAbilities() || [];
		const hasServer = abilities.some(
			( a ) =>
				a &&
				a.meta &&
				a.meta.annotations &&
				a.meta.annotations.serverRegistered
		);
		if ( hasServer ) {
			return true;
		}
		await new Promise( ( resolve ) => setTimeout( resolve, 100 ) );
	}
	return false;
}

/**
 * Resolve a target to an absolute wp-admin URL, or null when it points outside
 * wp-admin. Mirrors resolveAdminUrl() from the former tools/local.js.
 *
 * @param {string} target A full URL under wp-admin, or an admin-relative path.
 * @return {string|null} An absolute wp-admin URL, or null if out of bounds.
 */
function resolveAdminUrl( target ) {
	const cfg = globalThis.powerCoworker || {};
	const base = ( cfg.adminUrl || '/wp-admin/' ).replace( /\/+$/, '' ) + '/';
	const raw = String( target || '' ).trim();
	if ( '' === raw ) {
		return null;
	}
	// Resolve every target — absolute or admin-relative — through the URL
	// parser so `..` segments normalize before the bound check, and reject
	// anything that escapes wp-admin. A string prefix test is bypassable:
	// `http://site/wp-admin/../wp-login.php` starts with the base yet lands on
	// the login screen, and a hand-rolled `../` strip fails on `....//`, which
	// collapses to `../` on a single non-recursive pass and then normalizes out.
	const absolute = /^https?:\/\//i.test( raw );
	let baseUrl;
	let resolved;
	try {
		baseUrl = new URL( base, globalThis.location.origin );
		resolved = absolute
			? new URL( raw )
			: new URL( raw.replace( /^\/+/, '' ), baseUrl );
	} catch {
		return null;
	}
	if (
		resolved.origin !== baseUrl.origin ||
		resolved.username !== '' ||
		resolved.password !== '' ||
		! resolved.pathname.startsWith( baseUrl.pathname ) ||
		// Encoded dots/slashes and leftover `..` survive the parser and are
		// decoded by some servers (`AllowEncodedSlashes`, IIS), so they are
		// just as capable of leaving wp-admin as a literal `../`.
		adminPathEscapes( resolved.pathname )
	) {
		return null;
	}
	return resolved.href;
}

/**
 * Whether a resolved pathname still carries a traversal after URL parsing.
 *
 * @param {string} pathname `URL.pathname` after the WHATWG parser.
 * @return {boolean} True when the path must not be navigated to.
 */
function adminPathEscapes( pathname ) {
	return /%2e|%2f|%5c|%252e|%252f|%255c|\\|\.\./i.test( pathname );
}

// A navigation the navigate ability has resolved but not yet performed. The
// page must not unload from inside the ability: the harness still has to post
// the tool_result, and an unload that wins that race replays the navigate on
// the destination page (a reload loop with refresh: true) or strands the turn
// on a tool_use nobody will answer. So the ability records the intent and the
// harness commits it once the result has landed (see src-app/harness.js). The
// fallback timer only exists for a caller that never commits — a direct
// executeAbility() from outside the harness. When the harness binding is
// loaded it announces itself on `globalThis.powerCoworkerNavigationHandoff`
// and the fallback is not armed at all: its persist retries can outlast any
// fixed timer, and a timer that fired regardless would bring the race back.
const NAVIGATION_FALLBACK_MS = 15000;
let pendingNav = null;
let pendingNavTimer = null;

/**
 * Perform the pending navigation, if any.
 *
 * @return {boolean} True when a navigation was performed.
 */
function commitNavigation() {
	if ( ! pendingNav ) {
		return false;
	}
	clearTimeout( pendingNavTimer );
	pendingNavTimer = null;
	const intent = pendingNav;
	pendingNav = null;
	if ( intent.reload ) {
		globalThis.location.reload();
	} else {
		globalThis.location.assign( intent.url );
	}
	return true;
}

/**
 * Drop the pending navigation without performing it.
 */
function cancelNavigation() {
	clearTimeout( pendingNavTimer );
	pendingNavTimer = null;
	pendingNav = null;
}

/**
 * Record a navigation to perform once the tool_result has been posted.
 *
 * @param {{url?: string, reload?: boolean}} intent Where to go.
 */
function schedulePendingNavigation( intent ) {
	cancelNavigation();
	pendingNav = intent;
	if ( globalThis.powerCoworkerNavigationHandoff ) {
		return;
	}
	pendingNavTimer = setTimeout( commitNavigation, NAVIGATION_FALLBACK_MS );
}

// Register this plugin's client-only ability category + navigate tool.
try {
	registerAbilityCategory( 'power-coworker', {
		label: 'Power Coworker',
		description:
			'Browser-side actions provided by the Power Coworker plugin.',
	} );
} catch {
	// Category may already exist (e.g. popout re-registering) — ignore.
}

registerAbility( {
	name: 'power-coworker/navigate',
	label: 'Navigate',
	description:
		'Browser-only client tool in the WordPress Coworker plugin — available in wp-admin (the Coworker app page and the floating popout), not in the Power console. Navigate to a WordPress admin (wp-admin) page, or reload the current page. Use URL navigation sparingly — only when the user asks to be taken to a page, or when you must work interactively in wp-admin (e.g. block-editor tools). Pass refresh: true (without url) after actions that register new WordPress abilities — activating a plugin, creating a post type or taxonomy, etc. — so this page reloads, the ability catalog refreshes, and Power Coworker re-syncs on load; that reload is separate from opening another admin screen. For routine content changes, prefer create-<post_type>, update-<post_type>, and other direct abilities instead of opening admin screens. Only wp-admin pages can be reached — front-end and external URLs are rejected. To open a different admin screen, pass an admin-relative path such as "edit.php?post_type=page". The agent popout re-opens on the destination page and the conversation continues.',
	category: 'power-coworker',
	input_schema: {
		type: 'object',
		properties: {
			url: {
				type: 'string',
				description:
					'An admin-relative path (e.g. "edit.php?post_type=page") or a full URL under this site\'s wp-admin. Omit when using refresh: true.',
			},
			refresh: {
				type: 'boolean',
				description:
					'Reload the current admin page to pick up newly registered abilities. Use after plugin activation or registering post types/taxonomies. Mutually exclusive with url.',
			},
		},
	},
	output_schema: { type: 'object' },
	// Not confirmation-gated: idempotent navigation, nothing destructive.
	meta: {
		annotations: { readonly: false, destructive: false, idempotent: true },
	},
	permissionCallback: () => true,
	callback: async ( input ) => {
		// Models routinely emit stringified booleans, and `!!'false'` is true —
		// which would reload the page when the caller asked us not to. Accept
		// only values that unambiguously mean "yes".
		const rawRefresh = input && input.refresh;
		const refresh =
			true === rawRefresh || 'true' === rawRefresh || 1 === rawRefresh;
		const rawUrl = input && input.url ? String( input.url ).trim() : '';

		if ( refresh && rawUrl ) {
			throw new Error( 'Pass either refresh: true or url, not both.' );
		}

		if ( refresh ) {
			// A reload tears down the popout exactly like a navigation does, so
			// it needs the same auto-open flag — otherwise the run halts on a
			// reloaded page with the conversation surface collapsed.
			setPopoutAutoOpen();
			// Reload once the harness has posted the tool_result.
			schedulePendingNavigation( { reload: true } );
			return { refreshing: true };
		}

		const url = resolveAdminUrl( rawUrl );
		if ( ! url ) {
			throw new Error(
				'Navigation is limited to this site’s WordPress admin (wp-admin) pages. Pass a url, or refresh: true to reload the current page.'
			);
		}
		// Ask the popout on the destination page to open and resume the session.
		setPopoutAutoOpen();
		// Leave the page once the harness has posted the tool_result.
		schedulePendingNavigation( { url } );
		return { navigating_to: url };
	},
} );

// Restricted, agent-scoped tool (attached only via the ACF analyzer template):
// fetch a page's server-rendered HTML so the model can inspect JSON-LD/schema,
// meta tags, etc. Read-only (no confirmation); same-origin only.
const MAX_HTML_CHARS = 200000;
const RENDERED_DOM_TIMEOUT_MS = 20000;

/**
 * Whether a same-origin URL is a public front-end page rather than an admin,
 * login, or REST surface. The tool exists to inspect rendered output; letting
 * it reach wp-admin (options.php, export.php) or the REST API would hand a
 * prompt injection a read of everything the logged-in user can see.
 *
 * @param {URL} target Same-origin URL to check.
 * @return {boolean} True when the URL is a front-end page.
 */
function isFrontEndUrl( target ) {
	if ( target.username !== '' || target.password !== '' ) {
		return false;
	}
	const cfg = globalThis.powerCoworker || {};
	let adminPath = '/wp-admin/';
	try {
		adminPath = new URL( cfg.adminUrl || adminPath, target.origin )
			.pathname;
	} catch {
		// Keep the default.
	}
	if ( adminPathEscapes( target.pathname ) ) {
		return false;
	}
	const path = target.pathname.toLowerCase();
	if (
		path.startsWith( adminPath.toLowerCase() ) ||
		/(^|\/)wp-(admin|login|signup|activate|cron)(\/|\.php|$)/.test(
			path
		) ||
		/(^|\/)wp-json(\/|$)/.test( path ) ||
		/(^|\/)xmlrpc\.php$/.test( path )
	) {
		return false;
	}
	for ( const name of target.searchParams.keys() ) {
		if ( 'rest_route' === name.toLowerCase() ) {
			return false;
		}
	}
	return true;
}

const RENDERED_DOM_MAX_REDIRECTS = 5;

/**
 * Fetch a front-end URL without following redirects blindly. A 30x to
 * wp-admin, login, REST, or another origin would otherwise bypass
 * isFrontEndUrl, which only sees the requested URL.
 *
 * @param {string} href     Absolute same-origin URL already allowed as front-end.
 * @param {Object} init     Fetch init (credentials, headers, signal).
 * @param {number} hopsLeft Remaining redirects to follow.
 * @return {Promise<{ response: Response, url: string }>} Final response.
 */
async function fetchFrontEndHtml( href, init, hopsLeft ) {
	const response = await fetch( href, { ...init, redirect: 'manual' } );
	if ( response.status < 300 || response.status >= 400 ) {
		return { response, url: href };
	}
	if ( hopsLeft <= 0 ) {
		throw new Error( 'Too many redirects.' );
	}
	const location = response.headers.get( 'Location' );
	if ( ! location ) {
		throw new Error( 'Redirect is missing a Location header.' );
	}
	let next;
	try {
		next = new URL( location, href );
	} catch {
		throw new Error( 'Invalid redirect url.' );
	}
	if ( next.origin !== globalThis.location.origin ) {
		throw new Error( 'Only URLs on this site can be fetched.' );
	}
	if ( ! isFrontEndUrl( next ) ) {
		throw new Error(
			'Only front-end pages on this site can be fetched — not wp-admin, login, or REST API URLs.'
		);
	}
	return fetchFrontEndHtml( next.href, init, hopsLeft - 1 );
}

registerAbility( {
	name: 'power-coworker/get-rendered-dom',
	label: 'Get rendered DOM',
	description:
		'Fetch the server-rendered HTML of a page on this site (by its front-end URL) so you can inspect its rendered output — JSON-LD / schema.org blocks, meta tags, headings, and how field data appears. Only same-origin URLs on this site are allowed. Returns the raw HTML (truncated if very large).',
	category: 'power-coworker',
	input_schema: {
		type: 'object',
		properties: {
			url: {
				type: 'string',
				description:
					'The front-end URL (permalink) of a page on this site to fetch.',
			},
		},
		required: [ 'url' ],
	},
	output_schema: { type: 'object' },
	meta: {
		annotations: { readonly: true, destructive: false, idempotent: true },
	},
	permissionCallback: () => true,
	callback: async ( input ) => {
		const raw = String( ( input && input.url ) || '' ).trim();
		if ( ! raw ) {
			throw new Error( 'A url is required.' );
		}
		let target;
		try {
			target = new URL( raw, globalThis.location.origin );
		} catch {
			throw new Error( 'Invalid url.' );
		}
		if ( target.origin !== globalThis.location.origin ) {
			throw new Error( 'Only URLs on this site can be fetched.' );
		}
		if ( ! isFrontEndUrl( target ) ) {
			throw new Error(
				'Only front-end pages on this site can be fetched — not wp-admin, login, or REST API URLs.'
			);
		}
		// Anonymous fetch: an unauthenticated render is what schema and meta
		// inspection needs, and it keeps the user's cookies out of the request.
		const init = {
			credentials: 'omit',
			headers: { Accept: 'text/html' },
		};
		if ( typeof AbortSignal.timeout === 'function' ) {
			init.signal = AbortSignal.timeout( RENDERED_DOM_TIMEOUT_MS );
		}
		const { response, url: finalUrl } = await fetchFrontEndHtml(
			target.href,
			init,
			RENDERED_DOM_MAX_REDIRECTS
		);
		const html = ( await response.text() ).slice( 0, MAX_HTML_CHARS );
		return { url: finalUrl, status: response.status, html };
	},
} );

// Editor tools (restricted, attached only via the Editorial template). They read
// and write the block editor through the shared wp.data / wp.blocks globals, so
// they only work on a block-editor screen.
//
// Targeting is explicit by contract: an edit or insert names the block it acts
// on (client id, heading text, or top-level index) and gets the resolved target
// back, so an agent that has no cursor in the editor can place a change and
// confirm where it landed. The editor selection is only a convenience fallback
// for a user who has actually clicked a block — never a requirement.
const MAX_EDITOR_CHARS = 100000;
// Caps on the block outline returned with editor reads and errors: enough to
// address any block in a real post without turning a long page into an
// unusable tool result.
const MAX_OUTLINE_BLOCKS = 200;
const MAX_EXCERPT_CHARS = 120;
const MAX_LISTED_HEADINGS = 20;

/**
 * Resolve the block-editor store, or throw a helpful error off-editor.
 *
 * @return {Object} The `core/block-editor` select object.
 */
function blockEditorStore() {
	const data = globalThis.wp && globalThis.wp.data;
	const store =
		data &&
		typeof data.select === 'function' &&
		data.select( 'core/block-editor' );
	if ( ! store || typeof store.getBlocks !== 'function' ) {
		throw new Error( 'No block editor is open on this page.' );
	}
	return store;
}

/**
 * The post id currently open in the editor.
 *
 * @return {number|null} The open post id, or null when the editor store doesn't
 *                       report one (e.g. the site editor).
 */
function editorPostId() {
	const data = globalThis.wp && globalThis.wp.data;
	const editor =
		data &&
		typeof data.select === 'function' &&
		data.select( 'core/editor' );
	if ( ! editor || typeof editor.getCurrentPostId !== 'function' ) {
		return null;
	}
	const id = Number( editor.getCurrentPostId() );
	return Number.isFinite( id ) ? id : null;
}

/**
 * Check a caller-supplied postId against the post open in the editor, so a
 * placement can never silently land in a different post than the one the agent
 * believes it is editing.
 *
 * @param {Object} input Tool arguments.
 * @return {number|null} The post id open in the editor.
 */
function resolveEditorPost( input ) {
	const openId = editorPostId();
	const raw = input.postId;
	if ( raw === undefined || raw === null || '' === raw ) {
		return openId;
	}
	const wanted = Number( raw );
	if ( ! Number.isFinite( wanted ) ) {
		throw new TypeError( `postId must be a number; received '${ raw }'.` );
	}
	if ( null === openId ) {
		throw new Error(
			'This editor does not report which post is open, so postId cannot be verified. Omit postId to act on the open editor.'
		);
	}
	if ( wanted !== openId ) {
		throw new Error(
			`Post ${ wanted } is not open in this editor — post ${ openId } is. Open it first with power-coworker/navigate (url "post.php?post=${ wanted }&action=edit"), or edit it on the server with the update-<post_type> ability.`
		);
	}
	return openId;
}

/**
 * Plain text of a block attribute, which may be a string or a rich-text value.
 *
 * @param {*} value Attribute value.
 * @return {string} The attribute's text, or an empty string.
 */
function attributeText( value ) {
	if ( typeof value === 'string' ) {
		return value;
	}
	if ( value && typeof value.text === 'string' ) {
		return value.text;
	}
	return '';
}

/**
 * A block's human-readable text, tags stripped and whitespace collapsed. Used
 * for heading anchors and outline excerpts.
 *
 * @param {Object} block A block object.
 * @return {string} The block's text content.
 */
function blockText( block ) {
	const attributes = ( block && block.attributes ) || {};
	const raw =
		attributeText( attributes.content ) ||
		attributeText( attributes.text ) ||
		attributeText( attributes.title );
	return raw
		.replaceAll( /<[^>]*>/g, '' )
		.replaceAll( /\s+/g, ' ' )
		.trim();
}

/**
 * Flatten the editor's block tree into addressable entries — the catalog every
 * explicit target is resolved against, and what `get-editor-content` returns so
 * the agent knows which client ids and headings exist.
 *
 * @param {object[]} blocks         Blocks to walk.
 * @param {string}   [rootClientId] Client id of the parent block, if any.
 * @param {number}   [depth]        Nesting depth (0 = top level).
 * @param {object[]} [entries]      Accumulator.
 * @return {object[]} Flat, depth-first list of outline entries.
 */
function blockOutline( blocks, rootClientId = null, depth = 0, entries = [] ) {
	( blocks || [] ).forEach( ( block, index ) => {
		if ( ! block || entries.length >= MAX_OUTLINE_BLOCKS ) {
			return;
		}
		const text = blockText( block );
		const entry = {
			clientId: block.clientId,
			name: block.name || null,
			index,
			depth,
			rootClientId,
			heading: 'core/heading' === block.name && text ? text : null,
			excerpt: text.slice( 0, MAX_EXCERPT_CHARS ),
		};
		entries.push( entry );
		if ( block.innerBlocks && block.innerBlocks.length ) {
			blockOutline(
				block.innerBlocks,
				block.clientId,
				depth + 1,
				entries
			);
		}
	} );
	return entries;
}

/**
 * Build a recoverable error that names the targets that actually exist, so the
 * model's next attempt can succeed instead of retrying the same call.
 *
 * @param {string}   message What went wrong.
 * @param {object[]} outline Outline of the open editor.
 * @return {Error} The error to throw.
 */
function targetError( message, outline ) {
	const headings = outline
		.filter( ( entry ) => entry.heading )
		.slice( 0, MAX_LISTED_HEADINGS )
		.map( ( entry ) => `"${ entry.heading }"` );
	const known = headings.length
		? ` Headings in this post: ${ headings.join( ', ' ) }.`
		: '';
	return new Error(
		`${ message } Name the block explicitly with clientId, heading, or blockIndex — call power-coworker/get-editor-content first to list every block with its clientId.${ known }`
	);
}

/**
 * Find a heading block by its text: an exact (case-insensitive) match first,
 * then the first heading containing the anchor.
 *
 * @param {object[]} outline Outline of the open editor.
 * @param {string}   needle  Heading text to look for.
 * @return {Object|null} The matching outline entry, or null.
 */
function findHeading( outline, needle ) {
	const wanted = needle.toLowerCase();
	const headings = outline.filter( ( entry ) => entry.heading );
	return (
		headings.find( ( entry ) => entry.heading.toLowerCase() === wanted ) ||
		headings.find( ( entry ) =>
			entry.heading.toLowerCase().includes( wanted )
		) ||
		null
	);
}

/**
 * Resolve an explicit blockIndex against the top level of the post.
 *
 * @param {object[]} outline Outline of the open editor.
 * @param {*}        raw     Caller-supplied blockIndex.
 * @return {Object} The matching outline entry.
 */
function resolveBlockIndex( outline, raw ) {
	const index = Number( raw );
	if ( ! Number.isInteger( index ) || index < 0 ) {
		throw new Error(
			`blockIndex must be a whole number (0 = first block); received '${ raw }'.`
		);
	}
	const topLevel = outline.filter( ( entry ) => 0 === entry.depth );
	const entry = topLevel.find( ( candidate ) => candidate.index === index );
	if ( ! entry ) {
		throw targetError(
			`blockIndex ${ index } is out of range — this post has ${ topLevel.length } top-level block(s).`,
			outline
		);
	}
	return entry;
}

/**
 * Resolve the block an edit or insert acts on. Explicit targets win, in the
 * order clientId → heading → blockIndex; the editor selection is consulted only
 * when the caller named no target at all.
 *
 * @param {Object}   store   The `core/block-editor` select object.
 * @param {Object}   input   Tool arguments.
 * @param {object[]} outline Outline of the open editor.
 * @return {Object|null} The resolved target, or null when nothing was targeted
 *                       and nothing is selected.
 */
function resolveTarget( store, input, outline ) {
	const clientId = String( input.clientId || '' ).trim();
	if ( clientId ) {
		const entry = outline.find(
			( candidate ) => candidate.clientId === clientId
		);
		if ( ! entry ) {
			throw targetError(
				`No block with clientId '${ clientId }' is in the open editor.`,
				outline
			);
		}
		return { ...entry, resolvedBy: 'clientId' };
	}

	const heading = String( input.heading || '' ).trim();
	if ( heading ) {
		const entry = findHeading( outline, heading );
		if ( ! entry ) {
			throw targetError(
				`No heading matching '${ heading }' is in the open editor.`,
				outline
			);
		}
		return { ...entry, resolvedBy: 'heading' };
	}

	const rawIndex = input.blockIndex;
	if ( rawIndex !== undefined && rawIndex !== null && '' !== rawIndex ) {
		return {
			...resolveBlockIndex( outline, rawIndex ),
			resolvedBy: 'blockIndex',
		};
	}

	const selected =
		typeof store.getSelectedBlockClientId === 'function'
			? store.getSelectedBlockClientId()
			: null;
	if ( ! selected ) {
		return null;
	}
	const entry = outline.find(
		( candidate ) => candidate.clientId === selected
	);
	if ( entry ) {
		return { ...entry, resolvedBy: 'selection' };
	}
	// Selected but outside the outline (e.g. truncated by MAX_OUTLINE_BLOCKS):
	// fall back to the store's own positional selectors.
	return {
		clientId: selected,
		name: null,
		index:
			typeof store.getBlockIndex === 'function'
				? store.getBlockIndex( selected )
				: null,
		depth: null,
		rootClientId:
			typeof store.getBlockRootClientId === 'function'
				? store.getBlockRootClientId( selected ) || null
				: null,
		heading: null,
		excerpt: '',
		resolvedBy: 'selection',
	};
}

/**
 * The resolved target as reported back to the caller, so placement can be
 * confirmed (and re-targeted precisely on a follow-up call).
 *
 * @param {Object} target A resolved target.
 * @return {Object} The reportable target.
 */
function reportTarget( target ) {
	return {
		clientId: target.clientId,
		blockName: target.name,
		blockIndex: target.index,
		rootClientId: target.rootClientId,
		heading: target.heading,
		resolvedBy: target.resolvedBy,
	};
}

/**
 * Parse caller-supplied markup into blocks.
 *
 * `parse()` alone returns nothing for fragments it can't map to a block, which
 * dead-ended perfectly good content (a bare `<img>`, plain text) on "did not
 * parse into any blocks". Non-empty content now falls through to the same raw
 * handler the editor uses for pasted HTML, then to a literal HTML block.
 *
 * @param {*} content Caller-supplied block markup or HTML.
 * @return {object[]} The parsed blocks (never empty).
 */
function parseBlocks( content ) {
	const blocks = globalThis.wp.blocks;
	const raw = String(
		content === undefined || content === null ? '' : content
	).trim();
	if ( ! raw ) {
		throw new Error(
			'content is required: pass block markup (e.g. "<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->") or plain HTML (e.g. "<p>Hello</p>"), which is converted to blocks for you.'
		);
	}
	const parsed = ( blocks.parse( raw ) || [] ).filter( Boolean );
	if ( parsed.length ) {
		return parsed;
	}
	if ( typeof blocks.rawHandler === 'function' ) {
		const converted = ( blocks.rawHandler( { HTML: raw } ) || [] ).filter(
			Boolean
		);
		if ( converted.length ) {
			return converted;
		}
	}
	if ( typeof blocks.createBlock === 'function' ) {
		return [ blocks.createBlock( 'core/html', { content: raw } ) ];
	}
	throw new Error(
		'The provided content did not parse into any blocks. Pass block markup or plain HTML — for example "<p>Hello</p>".'
	);
}

/**
 * Resolve the block-editor dispatcher, or throw when the editor can't be
 * written to programmatically.
 *
 * @param {string} method The dispatch method the caller needs.
 * @return {Object} The `core/block-editor` dispatch object.
 */
function blockEditorDispatch( method ) {
	const dispatch = globalThis.wp.data.dispatch( 'core/block-editor' );
	const blocks = globalThis.wp.blocks;
	if (
		! blocks ||
		typeof blocks.parse !== 'function' ||
		! dispatch ||
		typeof dispatch[ method ] !== 'function'
	) {
		throw new Error( 'This editor does not support programmatic edits.' );
	}
	return dispatch;
}

registerAbility( {
	name: 'power-coworker/get-editor-content',
	label: 'Read editor content',
	description:
		'Read the open block editor: its post id, the serialized block markup, and an outline of every block with its clientId, name, top-level blockIndex and heading text. Call this before editing so you can target a block explicitly by clientId, heading or blockIndex — do not rely on a block being selected. Pass selectedOnly: true to read just the block the user has selected. Only works when a block editor is open.',
	category: 'power-coworker',
	input_schema: {
		type: 'object',
		properties: {
			selectedOnly: {
				type: 'boolean',
				description:
					'When true, return only the currently selected block.',
			},
		},
	},
	output_schema: { type: 'object' },
	meta: {
		annotations: { readonly: true, destructive: false, idempotent: true },
	},
	permissionCallback: () => true,
	callback: async ( input ) => {
		const store = blockEditorStore();
		const selectedOnly = !! ( input && input.selectedOnly );
		const blocks = selectedOnly
			? [ store.getSelectedBlock() ].filter( Boolean )
			: store.getBlocks();
		const serialize =
			globalThis.wp.blocks && globalThis.wp.blocks.serialize;
		const content = serialize ? String( serialize( blocks ) || '' ) : '';
		return {
			postId: editorPostId(),
			selectedOnly,
			blockCount: blocks.length,
			blocks: blockOutline( blocks ),
			content: content.slice( 0, MAX_EDITOR_CHARS ),
		};
	},
} );

registerAbility( {
	name: 'power-coworker/apply-editor-edit',
	label: 'Edit editor content',
	description:
		'Replace one block in the open block editor with new content. Provide block markup or plain HTML in `content`, and name the block to replace with `clientId`, `heading` (the text of a heading block) or `blockIndex` (0 = first top-level block) — call power-coworker/get-editor-content first to see those targets. No block needs to be selected; a selected block is only used when you name no target at all. Pass `postId` to assert which post you are editing. Returns the resolved target so you can confirm where the change landed. The change appears in the editor but is not saved until the user saves the post. Only works when a block editor is open — to change a post that is not open, use the update-<post_type> ability.',
	category: 'power-coworker',
	input_schema: {
		type: 'object',
		properties: {
			content: {
				type: 'string',
				description:
					'Block markup / HTML to insert in place of the target block. Plain HTML is converted to blocks for you.',
			},
			clientId: {
				type: 'string',
				description:
					'Client id of the block to replace, as returned by get-editor-content.',
			},
			heading: {
				type: 'string',
				description:
					'Text of the heading block to replace. Matched case-insensitively, exact match first.',
			},
			blockIndex: {
				type: 'integer',
				description:
					'Zero-based index of the top-level block to replace.',
			},
			postId: {
				type: 'integer',
				description:
					'Optional. The post you intend to edit; the call fails if a different post is open in the editor.',
			},
		},
		required: [ 'content' ],
	},
	output_schema: { type: 'object' },
	// Mutates the editor → confirmation before it runs.
	meta: {
		annotations: { readonly: false, destructive: true, idempotent: false },
	},
	permissionCallback: () => true,
	callback: async ( input ) => {
		const args = input || {};
		const store = blockEditorStore();
		const dispatch = blockEditorDispatch( 'replaceBlocks' );
		const postId = resolveEditorPost( args );
		const outline = blockOutline( store.getBlocks() );
		const target = resolveTarget( store, args, outline );
		if ( ! target ) {
			throw targetError(
				'No block was named to replace, and no block is selected in the editor.',
				outline
			);
		}
		const newBlocks = parseBlocks( args.content );
		dispatch.replaceBlocks( target.clientId, newBlocks );
		return {
			postId,
			replaced: target.clientId,
			target: reportTarget( target ),
			newBlockCount: newBlocks.length,
		};
	},
} );

// "after-selected" is the pre-BEES-696 name for "after", kept so an agent (or a
// stored plan) that learned the old vocabulary still places blocks correctly.
const INSERT_POSITIONS = new Set( [
	'after',
	'before',
	'start',
	'end',
	'after-selected',
] );

/**
 * Resolve where an insert lands: an index (and optional parent) in the open
 * editor, plus the anchor block it was measured from.
 *
 * @param {Object}   store   The `core/block-editor` select object.
 * @param {Object}   input   Tool arguments.
 * @param {object[]} outline Outline of the open editor.
 * @return {{ position: string, index: number, rootClientId: (string|undefined), anchor: (Object|null) }} The insertion point.
 */
function resolveInsertPoint( store, input, outline ) {
	const raw = String( input.position || '' )
		.trim()
		.toLowerCase();
	const position = raw || 'after';
	if ( ! INSERT_POSITIONS.has( position ) ) {
		throw new Error(
			`position must be one of "before", "after", "after-selected", "start" or "end"; received '${ raw }'.`
		);
	}
	const append = {
		position: 'end',
		index: store.getBlockCount(),
		rootClientId: undefined,
		anchor: null,
	};
	if ( 'start' === position ) {
		return {
			position: 'start',
			index: 0,
			rootClientId: undefined,
			anchor: null,
		};
	}
	if ( 'end' === position ) {
		return append;
	}
	const anchor = resolveTarget( store, input, outline );
	// Nothing named and nothing selected: append rather than fail — the caller
	// gets position "end" back and can re-place precisely if that isn't right.
	if ( ! anchor || ! Number.isInteger( anchor.index ) ) {
		return anchor ? { ...append, anchor } : append;
	}
	const before = 'before' === position;
	return {
		position: before ? 'before' : 'after',
		index: anchor.index + ( before ? 0 : 1 ),
		rootClientId: anchor.rootClientId || undefined,
		anchor,
	};
}

registerAbility( {
	name: 'power-coworker/insert-editor-blocks',
	label: 'Insert editor blocks',
	description:
		'Insert new block(s) into the open block editor. Provide block markup or plain HTML in `content` (plain HTML is converted to blocks for you). Place them explicitly: pass position "before" or "after" together with `clientId`, `heading` or `blockIndex` naming the anchor block, or position "start"/"end" for the top or bottom of the post — call power-coworker/get-editor-content first to see those targets. No block needs to be selected; a selected block is only used as the anchor when you name none, and with no anchor at all the blocks are appended at the end. Pass `postId` to assert which post you are editing. Returns the resolved insertion point so you can confirm where the blocks landed. The change appears in the editor but is not saved until the user saves the post. Only works when a block editor is open.',
	category: 'power-coworker',
	input_schema: {
		type: 'object',
		properties: {
			content: {
				type: 'string',
				description:
					'Block markup / HTML for the block(s) to insert. Plain HTML is converted to blocks for you.',
			},
			position: {
				type: 'string',
				enum: [ 'before', 'after', 'after-selected', 'start', 'end' ],
				description:
					'Where to insert relative to the anchor block: "after" (default) or "before"; or "start"/"end" for the top or bottom of the post. "after-selected" is a legacy alias for "after".',
			},
			clientId: {
				type: 'string',
				description:
					'Client id of the anchor block to insert before/after, as returned by get-editor-content.',
			},
			heading: {
				type: 'string',
				description:
					'Text of the heading block to insert before/after. Matched case-insensitively, exact match first.',
			},
			blockIndex: {
				type: 'integer',
				description:
					'Zero-based index of the top-level anchor block to insert before/after.',
			},
			postId: {
				type: 'integer',
				description:
					'Optional. The post you intend to edit; the call fails if a different post is open in the editor.',
			},
		},
		required: [ 'content' ],
	},
	output_schema: { type: 'object' },
	// Mutates the editor → confirmation before it runs.
	meta: {
		annotations: { readonly: false, destructive: true, idempotent: false },
	},
	permissionCallback: () => true,
	callback: async ( input ) => {
		const args = input || {};
		const store = blockEditorStore();
		const dispatch = blockEditorDispatch( 'insertBlocks' );
		const postId = resolveEditorPost( args );
		const outline = blockOutline( store.getBlocks() );
		const point = resolveInsertPoint( store, args, outline );
		const newBlocks = parseBlocks( args.content );
		dispatch.insertBlocks( newBlocks, point.index, point.rootClientId );
		return {
			postId,
			inserted: newBlocks.length,
			position: point.position,
			index: point.index,
			rootClientId: point.rootClientId || null,
			anchor: point.anchor ? reportTarget( point.anchor ) : null,
		};
	},
} );

// Session management tool. Following WordPress core's model, mutating tools are
// always gated — the read/modify boundary is the approval boundary. The tool is
// a single ability with an `action` enum + a flat parameter bag; which fields a
// given action needs is documented per-property and enforced by the app seam
// (which returns a recoverable error the model can act on). It has no
// browser-only logic of its own: it delegates to the React app via
// globalThis.powerCoworkerApp (installed by src-app/agentSeam.js), which owns
// api.js and the live session switch.

/**
 * Resolve the app seam the management ability delegates to, or throw a clear,
 * recoverable error when the app hasn't mounted yet.
 *
 * @return {Object} The `globalThis.powerCoworkerApp` seam.
 */
function appSeam() {
	const app = globalThis.powerCoworkerApp;
	if ( ! app ) {
		throw new Error(
			'The Power Coworker app is not ready yet. Try again in a moment.'
		);
	}
	return app;
}

registerAbility( {
	name: 'power-coworker/manage-sessions',
	label: 'Manage sessions',
	description:
		'Start, switch, message, or delete chat sessions — this is how you hand a request over to another agent, and how a task agent reports back. action "create" starts a new session with an agent (requires agent_id) and switches the user into it; pass "message" to hand the request over so that agent starts working immediately. action "switch" moves the user to an existing session (requires session_id); pass "message" to also send it a note. action "send" delivers a message to an existing session (requires session_id + message) WITHOUT moving the user — use this to report a completed task back to the session that handed it to you (its id is in the [agent-message from_session="…"] you received), so the user is not pulled away from what they are doing. action "delete" removes a session (requires session_id). Confirmed with the user before running.',
	category: 'power-coworker',
	input_schema: {
		type: 'object',
		properties: {
			action: {
				type: 'string',
				enum: [ 'create', 'switch', 'send', 'delete' ],
				description:
					'"create" a new session (and switch into it), "switch" to an existing one, "send" a message to one without switching, or "delete" one.',
			},
			agent_id: {
				type: 'string',
				description:
					'The agent to start the session with. Required when action is "create".',
			},
			message: {
				type: 'string',
				description:
					'Agent-to-agent message. With "create" it is the task you hand over (sent as the opening message). With "switch" it is an optional note sent to that session as you move there. With "send" it is required — the note/result delivered to that session without switching (e.g. reporting a completed task back to the session that delegated it).',
			},
			title: {
				type: 'string',
				description:
					'Optional title for the new session. Only used with "create".',
			},
			session_id: {
				type: 'string',
				description:
					'The session to switch to or delete. Required when action is "switch" or "delete".',
			},
		},
		required: [ 'action' ],
	},
	output_schema: { type: 'object' },
	meta: {
		annotations: { readonly: false, destructive: true, idempotent: false },
	},
	permissionCallback: () => true,
	callback: async ( input ) => appSeam().manageSessions( input || {} ),
} );

/**
 * Run an ability, honouring its permission check but skipping the client-side
 * Ajv input validation that @wordpress/abilities performs.
 *
 * Server abilities are discovered with WordPress-serialized JSON schemas — an
 * empty `properties` becomes `[]` (which Ajv cannot compile → "Invalid schema
 * provided") and some no-argument abilities are typed such that our `{}` is
 * rejected ("input is not of type null"). executeAbility() validates before it
 * ever calls the ability, so those failures happen with no REST request made.
 * The server re-validates input on its `/run` endpoint, so we invoke the
 * registered callback directly (REST for server abilities, the JS callback for
 * client ones) after the permission check. Falls back to executeAbility() when
 * the ability can't be resolved, preserving its error messages.
 *
 * @param {string} name      Ability name.
 * @param {Object} input     Ability arguments.
 * @param {Object} [context] Execution context ({ agentId }) forwarded to the
 *                           ability callback. Ordinary abilities ignore the
 *                           second argument.
 * @return {Promise<*>} The ability result.
 */
async function runAbility( name, input, context ) {
	await serverAbilitiesReady();
	const args = input === undefined || input === null ? {} : input;
	const ability = getAbilities().find( ( a ) => a.name === name );
	if ( ! ability || typeof ability.callback !== 'function' ) {
		return executeAbility( name, args );
	}
	if ( typeof ability.permissionCallback === 'function' ) {
		const allowed = await ability.permissionCallback( args );
		if ( ! allowed ) {
			const error = new Error(
				`Permission denied for ability: ${ name }`
			);
			error.code = 'ability_permission_denied';
			throw error;
		}
	}
	return ability.callback( args, context );
}

// Expose the seam for the classic app. `list` waits for server abilities to
// finish loading; `execute` runs the ability (REST for server abilities, the JS
// callback for client ones) — see runAbility for why we bypass Ajv validation.
globalThis.powerCoworkerAbilities = {
	ready: serverAbilitiesReady,
	list: async () => {
		if ( ! ( await serverAbilitiesReady() ) ) {
			throw new Error( 'Server abilities are not ready.' );
		}
		return getAbilities();
	},
	execute: ( name, input, agentId ) => runAbility( name, input, { agentId } ),
	// Navigation handoff (see schedulePendingNavigation).
	commitNavigation,
	cancelNavigation,
	pendingNavigation: () => ( pendingNav ? { ...pendingNav } : null ),
};

globalThis.dispatchEvent( new CustomEvent( 'power-coworker-abilities-ready' ) );
