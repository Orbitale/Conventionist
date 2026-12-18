import { redirect } from '@sveltejs/kit';
import { installDevMocks } from '#lib/api/dev-mocks.ts';
import { chooseLocale, localizePath, splitLocale, storedLocale } from '#lib/i18n/index.ts';
import { isTauri } from '#lib/instances/platform.ts';
import type { LayoutLoad } from './$types';

// Application monopage servie en site statique : aucune page n'est rendue côté serveur ni
// prérendue, les données viennent de l'API (docs/ARCHITECTURE.md §4.1). Toute URL est servie
// par la page de repli 200.html.
export const ssr = false;
export const prerender = false;
export const trailingSlash = 'never';

// Développement sans backend : simulations installées avant toute requête (sans effet ailleurs).
export const load: LayoutLoad = async ({ url }) => {
	await installDevMocks();
	if (!isTauri()) return;

	// Application : transport natif et instance active avant toute requête. Sans instance, il n'y a
	// rien d'autre à montrer que le choix de l'une d'elles (FS MOB-02).
	const { startNativeApp } = await import('#lib/instances/start.ts');
	const ready = await startNativeApp();
	const { locale, path } = splitLocale(url.pathname);
	if (!ready && path !== '/instances') {
		redirect(
			307,
			localizePath(
				locale ?? chooseLocale({ stored: storedLocale(), browser: navigator.languages }),
				'/instances'
			)
		);
	}
};
