import { error, redirect } from '@sveltejs/kit';
import {
	ADMIN_CRUD_OPERATIONS,
	ADMIN_CRUDS,
	hasAdminOperation,
	idQueryTarget,
	isItemOperation
} from '#lib/admin/paths.ts';
import { LOCALES } from '#lib/i18n/locales.ts';
import type { EntryGenerator, PageLoad } from './$types';

/**
 * `/{locale}/admin/{crud}/{operation}[/{id}]` (SvelteAdmin routes, docs/SVELTEADMIN.md §4): the id
 * of an item operation (view, edit) is the last path segment.
 * - `…/{operation}?id={id}` (transitional URLs) → 308 to `…/{operation}/{id}` (other query
 *   parameters kept);
 * - an unknown crud, an operation the crud does not have (SA-06), an item operation without id or
 *   a list/new URL with one → 404.
 */
export const load: PageLoad = ({ url, params }) => {
	// Only item operations read the query string (list/new shells are prerendered, where it is
	// not available).
	if (!params.id && isItemOperation(params.operation)) {
		const target = idQueryTarget(url);
		if (target) {
			redirect(308, target);
		}
	}
	if (!hasAdminOperation(params.crud, params.operation)) {
		error(404, 'Not Found');
	}
	if (isItemOperation(params.operation) !== !!params.id) {
		error(404, 'Not Found');
	}
};

/**
 * Static targets: the list and new shells of every crud are prerendered; item pages
 * (`…/view/{id}`, `…/edit/{id}`) are served by the SPA fallback.
 */
export const entries: EntryGenerator = () =>
	LOCALES.flatMap((locale) =>
		ADMIN_CRUDS.flatMap((crud) =>
			ADMIN_CRUD_OPERATIONS[crud]
				.filter((operation) => !isItemOperation(operation))
				.map((operation) => ({ locale, crud, operation }))
		)
	);
