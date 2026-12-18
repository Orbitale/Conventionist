import { redirect } from '@sveltejs/kit';
import { browser } from '$app/env';
import { APP_TARGET } from '#lib/api.ts';
import { accountsEnabled, loadInstances } from '#lib/instances.svelte.ts';
import { preferredLocale } from '#lib/i18n/index.ts';
import { unlocalizedPageLocale } from '#lib/i18n/locales.ts';
import { loadSession } from '#lib/stores/session.svelte.ts';
import type { PageLoad } from './$types';

/** `/` → `/{locale}` (PUB-001, legacy `IndexController::root`): the logged-in user's locale (web), else the
 * browser preference / stored choice. No `?lang=` (SPEC D-6). */
export const load: PageLoad = async () => {
	// The locale depends on the browser (preference, stored choice, session): decided client-side;
	// the server render / SPA shell shows the loading state meanwhile.
	if (!browser) {
		return;
	}
	// Tauri app: the session belongs to the active instance (remote: its server's accounts).
	await loadInstances();
	const accounts = accountsEnabled();
	const user = accounts ? await loadSession().catch(() => null) : null;
	redirect(
		307,
		`/${unlocalizedPageLocale(user?.locale, accounts ? 'web' : APP_TARGET, preferredLocale())}`
	);
};

/** Static targets: `/` stays the SPA fallback page (`index.html`), see `src/routes/+layout.ts`. */
export const prerender = false;
