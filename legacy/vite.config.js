// One codebase, three front-end targets selected by VITE_APP_TARGET:
// - tauri: prerendered static site + SPA fallback index.html (adapter-static), output `build/`
// - demo:  same, running the TS backend in the browser on sql.js, output `build-demo/`
// - web:   Node server (adapter-node, SSR) serving the app and the HTTP API, output `build-web/`
// See: https://svelte.dev/docs/kit/single-page-apps
// See: https://v2.tauri.app/start/frontend/sveltekit/ for more info
import adapterNode from '@sveltejs/adapter-node';
import adapterStatic from '@sveltejs/adapter-static';

import { vitePreprocess } from '@sveltejs/vite-plugin-svelte';
import { realpathSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
import { sveltekit } from '@sveltejs/kit/vite';

const host = process.env.TAURI_DEV_HOST;

/** Real path of the linked SvelteAdmin package (outside this project: allowed for the dev server). */
const SVELTE_ADMIN_DIR = realpathSync(
	fileURLToPath(new URL('./node_modules/@orbitale/svelte-admin', import.meta.url))
);

const TARGETS = ['tauri', 'demo', 'web'];
const target = process.env.VITE_APP_TARGET || 'tauri';
if (!TARGETS.includes(target)) {
	throw new Error(`Invalid VITE_APP_TARGET "${target}", expected one of: ${TARGETS.join(', ')}`);
}

function adapter() {
	if (target === 'web') {
		return adapterNode({ out: 'build-web' });
	}
	const out = target === 'demo' ? 'build-demo' : 'build';
	return adapterStatic({ pages: out, assets: out, fallback: 'index.html' });
}

/**
 * Prerendered pages of the static targets (tauri, demo; see `src/routes/+layout.ts`): every route
 * without a param is found by `*`; the routes under `[locale=locale]` are listed for each locale.
 * Routes with runtime ids (`[id]`, `[slug]`) are not prerendered (SPA fallback).
 */
const LOCALES = ['fr', 'en'];
const ADMIN_SECTIONS = [
	'events',
	'venues',
	'floors',
	'rooms',
	'booths',
	'activities',
	'time-slots',
	'scheduled-activities',
	'users',
	// Volunteer management (docs/VOLUNTEERS.md C.4).
	'volunteer-teams',
	'volunteer-posts',
	'volunteer-shifts',
	'volunteers'
];
/** @type {('*' | `/${string}`)[]} */
const PRERENDER_ENTRIES = [
	'*',
	...LOCALES.flatMap(
		(locale) =>
			/** @type {`/${string}`[]} */ ([
				`/${locale}`,
				`/${locale}/admin`,
				`/${locale}/admin/calendar`,
				`/${locale}/admin/volunteering`,
				// SvelteAdmin routes (`/{locale}/admin/{crud}/{operation}`) and the list URLs of the
				// earlier admin (redirect pages). Item pages (`…/view/{id}`, `…/edit/{id}`) are served
				// by the SPA fallback.
				...ADMIN_SECTIONS.flatMap((section) => [
					`/${locale}/admin/${section}`,
					...['list', 'new'].map((operation) => `/${locale}/admin/${section}/${operation}`)
				])
			])
	)
];

// https://vite.dev/config/
export default defineConfig({
	plugins: [
		sveltekit({
			preprocess: vitePreprocess(),
			adapter: adapter(),
			prerender: { entries: PRERENDER_ENTRIES },
			// Content-Security-Policy of the web target (F-17); SvelteKit adds a nonce to its inline
			// script. Styles stay 'unsafe-inline' (@event-calendar and Svelte set inline styles).
			csp:
				target === 'web'
					? {
							mode: 'nonce',
							directives: {
								'default-src': ['self'],
								'script-src': ['self'],
								'style-src': ['self', 'unsafe-inline'],
								'img-src': ['self', 'data:'],
								'font-src': ['self', 'data:'],
								'connect-src': ['self'],
								'object-src': ['none'],
								'base-uri': ['self'],
								'form-action': ['self'],
								'frame-ancestors': ['none']
							}
						}
					: undefined
		})
	],
	define: {
		__APP_TARGET__: JSON.stringify(target)
	},
	// The back office uses SvelteAdmin (`@orbitale/svelte-admin`, docs/SVELTEADMIN.md), linked from
	// its local build: its files must use this project's Svelte runtime and svelte-i18n store, not
	// the copies installed in the SvelteAdmin checkout.
	resolve: {
		dedupe: ['svelte', 'svelte-i18n']
	},
	ssr: {
		noExternal: ['@orbitale/svelte-admin']
	},
	// sql.js ships its own wasm file, loaded through a `?url` import. SvelteAdmin ships Svelte
	// components (compiled by the Svelte plugin, not pre-bundled).
	optimizeDeps: {
		exclude: ['sql.js', '@orbitale/svelte-admin']
	},
	// Vite options tailored for Tauri development and only applied in `tauri dev` or `tauri build`
	//
	// 1. prevent Vite from obscuring rust errors
	clearScreen: false,

	// 2. tauri expects a fixed port, fail if that port is not available
	server: {
		port: 1420,
		strictPort: true,
		host: host || false,
		hmr: host ? { protocol: 'ws', host, port: 1421 } : undefined,
		fs: {
			// The shared SQL migrations and fixtures live in `database/`, outside of `src/`.
			allow: ['database', 'translations', SVELTE_ADMIN_DIR]
		},
		watch: {
			// 3. tell Vite to ignore watching `src-tauri`
			ignored: ['**/src-tauri/**']
		}
	}
});
