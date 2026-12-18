import { locale } from '#lib/i18n/index.ts';

/** Localised legacy paths without locale prefix (`/event/...`): the path sets the locale. */
export function load() {
	locale.set('en');
	return { locale: 'en' };
}
