import { error } from '@sveltejs/kit';
import { loadInstance } from '#lib/api/instance.svelte.ts';
import { chooseLocale, localizePath, splitLocale, storedLocale } from '#lib/i18n/index.ts';
import { loadSession, session } from '#lib/session/session.svelte.ts';
import type { PageLoad } from './$types';

/** Attend au plus `ms` : la redirection ne doit pas dépendre d'un réseau lent. */
function within<T>(promise: Promise<T>, ms: number): Promise<T | undefined> {
	return Promise.race([
		promise.catch(() => undefined),
		new Promise<undefined>((resolve) => setTimeout(() => resolve(undefined), ms))
	]);
}

/**
 * Toute URL sans préfixe de langue est redirigée, par `+page.svelte`, vers la même page dans la
 * langue du compte, sinon celle mémorisée sur l'appareil, sinon celle du navigateur, sinon celle de
 * l'instance (FS PUB-11). Une URL à préfixe de langue est servie par `[locale=locale]`.
 */
export const load: PageLoad = async ({ url, parent }) => {
	// Les `load` s'exécutent en parallèle : dans l'application, celui de la racine pose d'abord le
	// transport natif et l'instance active, sans quoi la session serait lue au mauvais endroit.
	await parent();

	// Déjà préfixée et pourtant arrivée ici : la page n'existe pas (sinon, boucle de redirection).
	if (splitLocale(url.pathname).locale) error(404, 'Not Found');

	const [, info] = await Promise.all([within(loadSession(), 3000), within(loadInstance(), 3000)]);

	const locale = chooseLocale({
		account: session.account?.locale,
		stored: storedLocale(),
		browser: navigator.languages,
		instance: info?.locales
	});

	// L'ancre est ajoutée par `+page.svelte` : `load` n'a pas le droit de la lire.
	return { target: localizePath(locale, url.pathname) + url.search };
};
