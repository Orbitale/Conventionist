import { derived } from 'svelte/store';
import { locale } from '#lib/i18n/index.ts';
import { DEFAULT_LOCALE, isLocale } from '#lib/i18n/locales.ts';
import { isAdminCrud, isItemOperation, type AdminCrud, type AdminOperation } from './operations.ts';

/**
 * Back-office URLs (ADM-001, SPEC D-5): `/{locale}/admin/...` like the legacy EasyAdmin dashboard
 * (`#[AdminDashboard(routePath: '/{_locale}/admin')]`). The locale of these pages comes from the URL
 * (BR-048: the route locale wins over the user's locale).
 */
export function adminPath(localeName: string, path = ''): string {
	return `/${isLocale(localeName) ? localeName : DEFAULT_LOCALE}/admin${path}`;
}

/** `/{current locale}/admin`, for links: `href="{$adminBase}/venues/{id}"`. */
export const adminBase = derived(locale, ($locale) => adminPath($locale));

/** The back-office path without its locale prefix (`/fr/admin/venues` → `/admin/venues`), or `null`. */
export function unlocalizedAdminPath(pathname: string): string | null {
	const match = /^\/(?:fr|en)(\/admin(?:\/.*)?)$/.exec(pathname);
	return match ? match[1] : null;
}

export {
	ADMIN_CRUD_OPERATIONS,
	ADMIN_CRUDS,
	ADMIN_OPERATIONS,
	hasAdminOperation,
	isAdminCrud,
	isItemOperation,
	type AdminCrud,
	type AdminOperation
} from './operations.ts';

/**
 * URL of a crud operation: `/{locale}/admin/{crud}/{operation}[/{id}][?…]`. The `id` of an item
 * operation (view, edit, custom operations on one item) is a path segment, never `?id=`; the
 * other `params` with a value make the query string.
 */
export function adminUrl(
	localeName: string,
	crud: AdminCrud,
	operation: AdminOperation | string = 'list',
	params: Record<string, string | number | null | undefined> = {}
): string {
	const { id, ...rest } = params;
	const query = new URLSearchParams();
	for (const [key, value] of Object.entries(isItemOperation(operation) ? rest : params)) {
		if (value !== null && value !== undefined && value !== '') {
			query.set(key, String(value));
		}
	}
	const search = query.toString();
	const idSegment =
		isItemOperation(operation) && id !== null && id !== undefined && id !== ''
			? `/${encodeURIComponent(String(id))}`
			: '';
	return `${adminPath(localeName, `/${crud}/${operation}`)}${idSegment}${search ? `?${search}` : ''}`;
}

/**
 * URL of an item operation for SvelteAdmin's `UrlAction`s: `…/{crud}/{operation}/:id`, the `:id`
 * token being replaced (encoded) with the item's id (no `?id=` is appended).
 */
export function adminItemUrl(localeName: string, crud: AdminCrud, operation: string): string {
	return `${adminPath(localeName, `/${crud}/${operation}`)}/:id`;
}

/** `$adminUrls.edit('venues', id)` in components: the URL builders of the current locale. */
export const adminUrls = derived(locale, ($locale) => ({
	list: (crud: AdminCrud, params: Record<string, string | null | undefined> = {}) =>
		adminUrl($locale, crud, 'list', params),
	create: (crud: AdminCrud, params: Record<string, string | null | undefined> = {}) =>
		adminUrl($locale, crud, 'new', params),
	view: (crud: AdminCrud, id: string) => adminUrl($locale, crud, 'view', { id }),
	edit: (crud: AdminCrud, id: string) => adminUrl($locale, crud, 'edit', { id }),
	calendar: (eventId?: string | null) =>
		adminPath($locale, eventId ? `/calendar/${eventId}` : '/calendar'),
	volunteering: (eventId?: string | null) =>
		adminPath($locale, eventId ? `/volunteering/${eventId}` : '/volunteering')
}));

/**
 * URLs of the earlier hand-written back office (`/{locale}/admin/venues`, `/venues/{id}`,
 * `/venues/{id}/edit`), mapped to the SvelteAdmin routes; `null` when `pathname` is not one of
 * them (already a new URL, calendar, dashboard, unknown section). The query string is kept by the
 * caller.
 */
export function legacyAdminTarget(pathname: string): string | null {
	const match = /^\/(fr|en)\/admin\/([a-z-]+)(?:\/([^/]+))?(?:\/(edit))?\/?$/.exec(pathname);
	if (!match) {
		return null;
	}
	const [, localeName, crud, second, edit] = match;
	if (!isAdminCrud(crud)) {
		return null;
	}
	if (second === undefined) {
		return adminUrl(localeName, crud, 'list');
	}
	// Only ids (UUIDs) are old item URLs: `/venues/delete`, `/venues/nope` are 404s (SA-06), not
	// the view of an item "delete".
	if (!UUID.test(second)) {
		return null;
	}
	const id = decodeSegment(second);
	if (id === null) {
		return null;
	}
	return adminUrl(localeName, crud, edit ? 'edit' : 'view', { id });
}

/**
 * Transitional URLs `/{locale}/admin/{crud}/{operation}?id={id}&…` (before the id moved to the
 * path) → `/{locale}/admin/{crud}/{operation}/{id}?…` (other query parameters kept); `null` when
 * the URL has no `?id=` or is not an item operation.
 */
export function idQueryTarget(url: {
	pathname: string;
	searchParams: URLSearchParams;
}): string | null {
	const match = /^\/(fr|en)\/admin\/([a-z-]+)\/([a-z-]+)\/?$/.exec(url.pathname);
	const id = url.searchParams.get('id');
	if (!match || !id || !isAdminCrud(match[2]) || !isItemOperation(match[3])) {
		return null;
	}
	const rest = new URLSearchParams(url.searchParams);
	rest.delete('id');
	const search = rest.toString();
	return `${adminUrl(match[1], match[2], match[3], { id })}${search ? `?${search}` : ''}`;
}

/** Ids of every entity (UUID v4 text keys, conventionist-architecture). */
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

function decodeSegment(segment: string): string | null {
	try {
		return decodeURIComponent(segment);
	} catch {
		return null;
	}
}
