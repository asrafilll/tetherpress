module.exports = {
	root: true,
	extends: [ 'plugin:@wordpress/eslint-plugin/recommended' ],
	env: { browser: true },
	settings: {
		// React and ReactDOM come from WordPress (wp-element), not package.json.
		'import/core-modules': [ 'react', 'react-dom', 'react-dom/client' ],
	},
	rules: {
		// Components document props by name; types live in the code.
		'jsdoc/require-param-type': 'off',
		'jsdoc/require-param': 'off',
		'jsdoc/require-returns': 'off',
		'no-nested-ternary': 'off',
	},
};
