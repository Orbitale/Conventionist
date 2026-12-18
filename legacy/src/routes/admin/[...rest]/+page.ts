import { redirect } from '@sveltejs/kit';
import { browser } from '$app/env';
import { adminPath } from '#lib/admin/paths.ts';
import { APP_TARGET } from '#lib/api.ts';
import { accountsEnabled, loadInstances } from '#lib/instances.svelte.ts';
import { preferredLocale } from '#lib/i18n/index.ts';
import { unlocalizedPageLocale } from '#lib/i18n/locales.ts';
import { loadSession } from '#lib/stores/session.svelte.ts';
import type { PageLoad } from './$types';

/**
 * ADM-001 (SPEC D-5): the back office moved to `/{locale}/admin/...` (legacy URLs). The earlier
 * `/admin/...` URLs of the rewrite redirect there, keeping the path and the query. These URLs
 * have no locale: the logged-in user's locale (web), then the browser preference / stored choice.
 */
export const load: PageLoad = async ({ params, url }) => {
	// Decided in the browser (session, preference); the server render shows the loading state.
	if (!browser) {
		return;
	}
	// Tauri app: the session belongs to the active instance (remote: its server's accounts).
	await loadInstances();
	const accounts = accountsEnabled();
	const user = accounts ? await loadSession().catch(() => null) : null;
	const target = unlocalizedPageLocale(
		user?.locale,
		accounts ? 'web' : APP_TARGET,
		preferredLocale()
	);
	redirect(307, `${adminPath(target, params.rest ? `/${params.rest}` : '')}${url.search}`);
};

export const prerender = false;
