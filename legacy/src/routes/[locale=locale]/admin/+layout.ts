import { locale } from '#lib/i18n/index.ts';
import type { LayoutLoad } from './$types';

/**
 * ADM-001 (SPEC D-5): the back office lives under `/{locale}/admin`, like the legacy EasyAdmin
 * dashboard; the URL locale wins (BR-048: no user locale here).
 */
export const load: LayoutLoad = ({ params }) => {
	locale.set(params.locale);
	return { locale: params.locale };
};
