/**
 * @wordpress/scripts defaults, plus: no size warnings (the admin app loads only
 * on TetherPress screens) and no RTL copy of the stylesheet emitted twice.
 */
const defaults = require( '@wordpress/scripts/config/webpack.config' );

module.exports = {
	...defaults,
	performance: { hints: false },
};
