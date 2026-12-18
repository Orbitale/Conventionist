/** Ends of a navigation, as given by `beforeNavigate` (only what the guard needs). */
interface NavigationEnd {
	params: Record<string, string> | null;
	route: { id: string | null };
	url: URL;
}

/**
 * QUIRKS-2 N-01: a language switch of the same page (`/en/admin/activities/new` →
 * `/fr/admin/activities/new`) keeps the page's components, so a form keeps what was typed: the
 * unsaved-changes guard lets it through without a (false) warning.
 */
export function isLocaleSwitch(
	from: NavigationEnd | null | undefined,
	to: NavigationEnd | null | undefined
): boolean {
	if (!from || !to || !from.route.id || from.route.id !== to.route.id) {
		return false;
	}
	if (from.url.search !== to.url.search || from.url.hash !== to.url.hash) {
		return false;
	}
	const a = from.params ?? {};
	const b = to.params ?? {};
	const keys = new Set([...Object.keys(a), ...Object.keys(b)]);
	keys.delete('locale');
	return [...keys].every((key) => a[key] === b[key]) && a.locale !== b.locale;
}
