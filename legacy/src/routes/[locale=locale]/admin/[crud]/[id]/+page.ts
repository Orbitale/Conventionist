import { error, redirect } from '@sveltejs/kit';
import { legacyAdminTarget } from '#lib/admin/paths.ts';
import type { PageLoad } from './$types';

/**
 * `/{locale}/admin/{crud}/{id}` (view URL of the earlier admin) → `/{locale}/admin/{crud}/view/{id}`
 * (query string kept); anything else (`/venues/delete`, `/venues/nope`) is a real 404 (SA-06).
 * Known operations (`/venues/list`) are served by `[operation=operation]/[[id]]`.
 */
export const load: PageLoad = ({ url }) => {
	const target = legacyAdminTarget(url.pathname);
	if (target) {
		redirect(308, `${target}${url.search}`);
	}
	error(404, 'Not Found');
};

export const prerender = false;
