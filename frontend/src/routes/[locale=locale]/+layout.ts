import { error } from '@sveltejs/kit';
import { isLocale, rememberLocale, setupI18n, type Locale } from '#lib/i18n/index.ts';
import { validRouteParams } from '#lib/ui/route-params.ts';
import type { LayoutLoad } from './$types';

export const load: LayoutLoad = ({ params, route }): { locale: Locale } => {
	if (!isLocale(params.locale)) error(404);

	// `route.id` lu : contrôle refait à chaque changement de page, pas seulement au chargement.
	if (!route.id || !validRouteParams(params)) error(404);

	setupI18n(params.locale);
	// La langue choisie dans l'URL est mémorisée sur l'appareil (FS PUB-11).
	rememberLocale(params.locale);

	return { locale: params.locale };
};
