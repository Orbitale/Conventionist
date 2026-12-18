/**
 * QUIRKS-2 Q-15: the last query string of each back-office list (`?page=2&q=…`), so that the
 * breadcrumb "Activities" link of a detail or edit page goes back to the list as it was left.
 * Memory only: a reload starts from the bare lists again.
 */
const lastQueries = new Map<string, string>();

/** Called by the list on every URL change (`search` with `?`, or `''`). */
export function rememberListQuery(pathname: string, search: string): void {
	if (search && search !== '?') {
		lastQueries.set(pathname, search);
	} else {
		lastQueries.delete(pathname);
	}
}

/** `href` of a list with its remembered query string, when `href` has no query of its own. */
export function withListQuery(href: string): string {
	if (href.includes('?') || href.includes('#')) {
		return href;
	}
	return `${href}${lastQueries.get(href) ?? ''}`;
}

/** Tests only. */
export function _forgetListQueries(): void {
	lastQueries.clear();
}
