import { locale } from '#lib/i18n/index.ts';

/** Localised legacy paths without locale prefix (`/evenement/...`): the path sets the locale. */
export function load() {
	locale.set('fr');
	return { locale: 'fr' };
}
