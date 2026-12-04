const { watch } = require( 'node:fs' );
const path = require( 'node:path' );

const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const {
	withPrebuiltCssRules,
} = require( '../../../scripts/js/webpack/iwds-prebuilt-css.cjs' );

/** Linked `file:` deps — webpack must not treat dist/ as immutable node_modules. */
const IWDS_DIST = path.resolve( __dirname, '../../../design/iwds/dist' );
const IWDS_PACKAGE = path.resolve( __dirname, 'node_modules/iwds' );
const COWORKER_UI_DIST = path.resolve(
	__dirname,
	'../../../lib/js/coworker-ui/dist'
);
const COWORKER_UI_PACKAGE = path.resolve(
	__dirname,
	'node_modules/@wpengine/coworker-ui'
);
const AGENT_HARNESS_DIST = path.resolve(
	__dirname,
	'../../../lib/js/agent-harness/dist'
);
const AGENT_HARNESS_PACKAGE = path.resolve(
	__dirname,
	'node_modules/@wpengine/agent-harness'
);

/**
 * The linked watch compilers write into `design/iwds/dist`,
 * `lib/js/coworker-ui/dist` and `lib/js/agent-harness/dist`. Webpack resolves
 * those trees through `node_modules` symlinks, and on macOS FSEvents on the
 * symlink path do not fire when the real files change — so `wp-scripts start`
 * never rebuilds after a linked watch compile. Watch the real dist trees and
 * invalidate.
 */
class WatchLinkedDistPlugin {
	/**
	 * @param {string[]} dirs Absolute paths to watch.
	 */
	constructor( dirs ) {
		this.dirs = dirs;
	}

	/**
	 * @param {import('webpack').Compiler} compiler Webpack compiler.
	 */
	apply( compiler ) {
		const watchers = [];
		let timer;

		compiler.hooks.watchRun.tap( 'WatchLinkedDist', () => {
			if ( watchers.length > 0 ) {
				return;
			}
			for ( const dir of this.dirs ) {
				try {
					watchers.push(
						watch( dir, { recursive: true }, () => {
							clearTimeout( timer );
							timer = setTimeout( () => {
								compiler.watching?.invalidate();
							}, 250 );
						} )
					);
				} catch {
					// recursive fs.watch is unavailable; unmanagedPaths is the fallback.
				}
			}
		} );

		compiler.hooks.watchClose.tap( 'WatchLinkedDist', () => {
			clearTimeout( timer );
			for ( const fsWatcher of watchers ) {
				fsWatcher.close();
			}
			watchers.length = 0;
		} );
	}
}

module.exports = {
	...defaultConfig,
	snapshot: {
		...defaultConfig.snapshot,
		unmanagedPaths: [
			...( defaultConfig.snapshot?.unmanagedPaths ?? [] ),
			IWDS_DIST,
			IWDS_PACKAGE,
			COWORKER_UI_DIST,
			COWORKER_UI_PACKAGE,
			AGENT_HARNESS_DIST,
			AGENT_HARNESS_PACKAGE,
		],
	},
	watchOptions: {
		...defaultConfig.watchOptions,
		followSymlinks: true,
	},
	entry: {
		app: path.resolve( __dirname, 'src-app/app.js' ),
		popout: path.resolve( __dirname, 'src-app/popout.js' ),
		'debug-health': path.resolve( __dirname, 'src-app/debug-health.js' ),
	},
	output: {
		...defaultConfig.output,
		filename: '[name].js',
	},
	plugins: [
		...( defaultConfig.plugins ?? [] ),
		new WatchLinkedDistPlugin( [
			IWDS_DIST,
			COWORKER_UI_DIST,
			AGENT_HARNESS_DIST,
		] ),
	],
	module: {
		...defaultConfig.module,
		rules: withPrebuiltCssRules( defaultConfig.module.rules ),
	},
};
