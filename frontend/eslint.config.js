import js from '@eslint/js';
import prettier from 'eslint-config-prettier';
import svelte from 'eslint-plugin-svelte';
import globals from 'globals';
import ts from 'typescript-eslint';

/**
 * Règle d'architecture (docs/ARCHITECTURE.md §4.3) : aucun appel réseau hors de `src/lib/api`.
 * Tout passe par le client généré et son unique point de passage `src/lib/api/http.ts`.
 */
/** @type {import('eslint').Linter.RulesRecord} */
const noNetworkOutsideApi = {
	'no-restricted-globals': [
		'error',
		{
			name: 'fetch',
			message: 'Aucun appel réseau hors de src/lib/api : utilisez le client généré.'
		},
		{ name: 'XMLHttpRequest', message: 'Aucun appel réseau hors de src/lib/api.' },
		{ name: 'EventSource', message: 'Aucun appel réseau hors de src/lib/api.' },
		{ name: 'WebSocket', message: 'Aucun appel réseau hors de src/lib/api.' }
	],
	'no-restricted-properties': [
		'error',
		{ object: 'window', property: 'fetch', message: 'Aucun appel réseau hors de src/lib/api.' },
		{ object: 'globalThis', property: 'fetch', message: 'Aucun appel réseau hors de src/lib/api.' },
		{
			object: 'navigator',
			property: 'sendBeacon',
			message: 'Aucun appel réseau hors de src/lib/api.'
		}
	]
};

/**
 * Aucun HTML injecté (SEC-08) : le texte riche passe par `src/lib/session/sanitize.ts`, qui construit
 * des nœuds. Une exception se justifie sur sa ligne.
 */
const HTML_MESSAGE =
	'HTML injecté : construisez des nœuds (src/lib/session/sanitize.ts) ou justifiez sur la ligne.';
const PROPERTIES = '/^(innerHTML|outerHTML|srcdoc)$/';
const METHODS =
	'/^(insertAdjacentHTML|setHTMLUnsafe|parseHTMLUnsafe|createContextualFragment|writeln)$/';
/** @type {import('eslint').Linter.RulesRecord} */
const noInjectedHtml = {
	'no-restricted-syntax': [
		'error',
		...[
			`AssignmentExpression > MemberExpression.left[property.name=${PROPERTIES}]`,
			`AssignmentExpression > MemberExpression.left[property.value=${PROPERTIES}]`,
			`CallExpression > MemberExpression.callee[property.name=${METHODS}]`,
			"CallExpression[callee.object.name='document'][callee.property.name='write']",
			"CallExpression[callee.property.name='execCommand'] > Literal[value=/^insertHTML$/i]"
		].map((selector) => ({ selector, message: HTML_MESSAGE }))
	]
};

export default ts.config(
	{
		ignores: [
			'build/',
			'.agents/',
			'.svelte-kit/',
			'node_modules/',
			'vendor/',
			'src-tauri/',
			'src/lib/api/generated/',
			'test-results/',
			'playwright-report/'
		]
	},
	js.configs.recommended,
	...ts.configs.recommended,
	...svelte.configs.recommended,
	prettier,
	...svelte.configs.prettier,
	{
		languageOptions: { globals: { ...globals.browser, ...globals.node } }
	},
	{
		files: ['**/*.svelte', '**/*.svelte.ts'],
		languageOptions: { parserOptions: { parser: ts.parser } }
	},
	{
		files: ['src/**'],
		ignores: ['src/lib/api/**', 'src/service-worker/**'],
		rules: noNetworkOutsideApi
	},
	{ files: ['src/**'], rules: noInjectedHtml }
);
