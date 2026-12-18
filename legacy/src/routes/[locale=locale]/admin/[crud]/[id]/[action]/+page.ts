import { error, redirect } from '@sveltejs/kit';
import { legacyAdminTarget } from '#lib/admin/paths.ts';
import type { PageLoad } from './$types';

/**
 * `/{locale}/admin/{crud}/{id}/edit` (earlier admin) → `/{locale}/admin/{crud}/edit/{id}` (query
 * string kept); anything else is a real 404 (SA-06).
 */
export const load: PageLoad = ({ url }) => {
	const target = legacyAdminTarget(url.pathname);
	if (target) {
		redirect(308, `${target}${url.search}`);
	}
	error(404, 'Not Found');
};

export const prerender = false;
