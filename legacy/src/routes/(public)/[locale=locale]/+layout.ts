import { locale } from '#lib/i18n/index.ts';
import type { LayoutLoad } from './$types';

/** The public site is localised by URL (`/fr/...`, `/en/...`), like the legacy routes. */
export const load: LayoutLoad = ({ params }) => {
	locale.set(params.locale);
	return { locale: params.locale };
};
