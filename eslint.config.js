'use strict';

const { defineConfig, globalIgnores } = require( 'eslint/config' );
const wikimedia = require( 'eslint-config-wikimedia/flat' );

// Directories with their own config, which other configs don't apply to.
// These were directories with `"root": true` in .eslintrc.json.
const rootDirs = {
	modules: [ 'modules/**' ],
	selenium: [ 'tests/selenium/**' ]
};

module.exports = defineConfig( [
	globalIgnores( [
		// Build
		'vendor/',
		'docs/',
		'coverage/',

		// Language files written automatically by TranslateWiki
		'**/i18n/**/*.json',
		'!**/i18n/**/en.json',
		'!**/i18n/**/qqq.json'
	] ),

	// Gruntfile.js, etc.
	{
		ignores: Object.values( rootDirs ).flat(),
		extends: [ wikimedia( 'server' ) ]
	},

	// Code which runs in MediaWiki
	{
		files: rootDirs.modules,
		extends: [ wikimedia( 'client', 'jquery', 'mediawiki' ) ],
		rules: {
			'no-jquery/no-global-selector': 'off',
			'no-jquery/no-done-fail': 'warn'
		}
	},
	{
		files: [ 'modules/**/*.vue' ],
		extends: [ wikimedia( 'client/common', 'vue3/es2017' ) ],
		rules: {
			'max-len': 'off',
			'vue/component-name-in-template-casing': [ 'error', 'kebab-case' ],
			'vue/max-len': [ 'error', {
				code: 120,
				template: 120,
				comments: 120
			} ]
		}
	},
	{
		files: [ 'modules/ve-abusefilter/**' ],
		languageOptions: {
			globals: {
				ve: 'readonly'
			}
		}
	},

	// Tests
	{
		files: [ 'tests/jest/**' ],
		extends: [ wikimedia( 'jest' ) ]
	},
	{
		files: rootDirs.selenium,
		extends: [ wikimedia( 'selenium' ) ],
		languageOptions: {
			ecmaVersion: 2022,
			sourceType: 'module'
		}
	}
] );
