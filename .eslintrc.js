module.exports = {
	extends: [ 'plugin:@wordpress/eslint-plugin/recommended' ],
	rules: {
		// Types are declared in TypeScript; JSDoc @param duplication adds noise.
		'jsdoc/require-param': 'off',
	},
	settings: {
		'import/resolver': { node: { extensions: [ '.js', '.ts', '.tsx' ] } },
	},
	overrides: [
		{
			files: [ 'tests/js/**' ],
			env: { jest: true },
		},
	],
};
