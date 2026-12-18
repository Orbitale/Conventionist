/**
 * Supported locales. Kept free of imports: `src/params.ts` (route matchers) is loaded by Node at
 * build time, outside of Vite, so it cannot import the JSON message files.
 */
export const LOCALES = ['fr', 'en'] as const;
export type Locale = (typeof LOCALES)[number];
export const DEFAULT_LOCALE: Locale = 'fr';

export function isLocale(value: string | null | undefined): value is Locale {
	return !!value && (LOCALES as readonly string[]).includes(value);
}

/**
 * BR-048 on pages whose URL has no locale (old `/admin/...` URLs): the logged-in user's locale
 * (AUTH-012, web target only: the local admin of tauri/demo has none), then `fallback` (the browser
 * preference / stored choice). Pages with a locale in their URL (public site, `/{locale}/admin`)
 * never use it: the URL locale always wins. There is no `?lang=` query parameter (SPEC D-6).
 */
export function unlocalizedPageLocale(
	userLocale: string | null | undefined,
	target: string,
	fallback: Locale
): Locale {
	if (target === 'web' && isLocale(userLocale)) {
		return userLocale;
	}
	return fallback;
}
