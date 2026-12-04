const path = require( 'node:path' );

const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const {
	withPrebuiltCssRules,
} = require( '../../../scripts/js/webpack/iwds-prebuilt-css.cjs' );

/** Linked `file:` dep — webpack must not treat dist/ as immutable node_modules. */
const IWDS_DIST = path.resolve( __dirname, '../../../design/iwds/dist' );
const IWDS_PACKAGE = path.resolve( __dirname, 'node_modules/iwds' );

module.exports = {
	...defaultConfig,
	snapshot: {
		...defaultConfig.snapshot,
		unmanagedPaths: [
			...( defaultConfig.snapshot?.unmanagedPaths ?? [] ),
			IWDS_DIST,
			IWDS_PACKAGE,
		],
	},
	watchOptions: {
		...defaultConfig.watchOptions,
		followSymlinks: true,
	},
	entry: {
		index: path.resolve( __dirname, 'src-app/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'build' ),
		filename: '[name].js',
	},
	module: {
		...defaultConfig.module,
		rules: withPrebuiltCssRules( defaultConfig.module.rules ),
	},
};
