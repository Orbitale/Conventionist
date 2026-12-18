import { error, redirect } from '@sveltejs/kit';
import { ADMIN_CRUDS, adminUrl, isAdminCrud } from '#lib/admin/paths.ts';
import { LOCALES } from '#lib/i18n/locales.ts';
import type { EntryGenerator, PageLoad } from './$types';

/**
 * `/{locale}/admin/{crud}` (list URL of the earlier admin) → `/{locale}/admin/{crud}/list`; an
 * unknown section is a real 404 (REVIEW-SVELTEADMIN SA-06).
 */
export const load: PageLoad = ({ params }) => {
	if (isAdminCrud(params.crud)) {
		redirect(308, adminUrl(params.locale, params.crud, 'list'));
	}
	error(404, 'Not Found');
};

export const entries: EntryGenerator = () =>
	LOCALES.flatMap((locale) => ADMIN_CRUDS.map((crud) => ({ locale, crud })));
