import { browser } from '$app/env';
import { loadInstances } from '#lib/instances.svelte.ts';
import type { CurrentUser } from '#lib/types.ts';
import type { LayoutLoad } from './$types';

// Server-side rendering is on for every target (no browser-only code runs during rendering: data
// is loaded by `api_call` in effects / `onMount`, so pages render their loading state first).
// - tauri, demo (adapter-static): every static route is **prerendered** to a real HTML file;
//   routes that need runtime data in their URL (`[id]`, `[slug]`...) or exist on the web target
//   only opt out with `prerender = false` and are served by the SPA fallback (`index.html`).
// - web (adapter-node): pages are rendered on each request, so that `hooks.server.ts` (security
//   headers, CSP nonce, session, reset links) applies to every page.
// See: https://svelte.dev/docs/kit/page-options
export const ssr = true;
export const prerender = __APP_TARGET__ !== 'web';

/**
 * QUIRKS-2 Q-35 (web target): the session's user (`current_user`) is resolved while the server
 * renders the page, so that the navbar is rendered with the account links from the first paint.
 * SvelteKit forwards the session cookie of the page request to this same-origin `fetch` and
 * inlines its answer in the page, so the browser does not request it again when it hydrates.
 * `sessionUser` is `undefined` when unknown (other targets, failure): the layouts then ask the
 * backend themselves (`loadSession`).
 */
export const load: LayoutLoad = async ({ fetch }) => {
	// docs/INSTANCES.md §5 (Tauri app): the active instance decides the backend and whether there
	// are accounts; it is known before any page runs (`api_call` waits for it anyway).
	if (__APP_TARGET__ === 'tauri' && browser) {
		await loadInstances();
	}
	if (__APP_TARGET__ !== 'web') {
		return { sessionUser: undefined };
	}
	try {
		const response = await fetch('/api/commands/current_user', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
			body: '{}'
		});
		if (!response.ok) {
			return { sessionUser: undefined };
		}
		return { sessionUser: (await response.json()) as CurrentUser | null };
	} catch {
		return { sessionUser: undefined };
	}
};
