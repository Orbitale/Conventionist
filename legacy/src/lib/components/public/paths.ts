import { DEFAULT_LOCALE, isLocale, type Locale } from '#lib/i18n/locales.ts';

/**
 * Localised public URLs, ported from the Symfony localized routes (`src/Controller/Public/*`): the
 * home page carries the locale as a prefix (`/fr`, `/en`), the other public pages have one path per
 * locale and no prefix (SPEC section 4.1, 4.3).
 */
const LOCALIZED: Record<string, Record<Locale, string>> = {
	event: { fr: '/evenement', en: '/event' },
	registerToActivity: { fr: '/inscription/activite', en: '/register/activity' },
	submitActivityToSlot: { fr: '/inscription/creneau', en: '/register/slot' },
	register: { fr: '/inscription', en: '/register' },
	login: { fr: '/connexion', en: '/login' },
	verifyEmail: { fr: '/verification-email', en: '/verify-email' },
	passwordRequest: {
		fr: '/mot-de-passe/demande-reinitialisation',
		en: '/password/request-reset'
	},
	passwordReset: { fr: '/mot-de-passe/reinitialiser', en: '/password/reset' }
};

/**
 * Volunteer pages (docs/VOLUNTEERS.md C.4): new pages, with the locale prefix like the home page
 * (`/fr/benevolat/{slug}`, `/en/volunteering/{slug}`) and a localised "my space" segment.
 */
const VOLUNTEERING: Record<Locale, { base: string; me: string }> = {
	fr: { base: '/fr/benevolat', me: 'mon-espace' },
	en: { base: '/en/volunteering', me: 'me' }
};
const VOLUNTEERING_PATH =
	/^\/(?:fr\/benevolat|en\/volunteering)\/([^/]+)(?:\/(mon-espace|me))?\/?$/;

function loc(locale: string): Locale {
	return isLocale(locale) ? locale : DEFAULT_LOCALE;
}

const segment = (value: string) => encodeURIComponent(value);

export const paths = {
	home: (locale: string) => `/${loc(locale)}`,
	event: (locale: string, slug: string) => `${LOCALIZED.event[loc(locale)]}/${segment(slug)}`,
	registerToActivity: (locale: string, scheduledActivityId: string) =>
		`${LOCALIZED.registerToActivity[loc(locale)]}/${segment(scheduledActivityId)}`,
	submitActivityToSlot: (locale: string, timeSlotId: string) =>
		`${LOCALIZED.submitActivityToSlot[loc(locale)]}/${segment(timeSlotId)}`,
	register: (locale: string) => LOCALIZED.register[loc(locale)],
	login: (locale: string, target?: string | null) => {
		const path = LOCALIZED.login[loc(locale)];
		const safe = safeRedirect(target);
		return safe ? `${path}?target=${encodeURIComponent(safe)}` : path;
	},
	verifyEmail: (locale: string) => LOCALIZED.verifyEmail[loc(locale)],
	passwordRequest: (locale: string) => LOCALIZED.passwordRequest[loc(locale)],
	/** AUTH-011 form, without token (the token lives in the server-side reset session). */
	passwordReset: (locale: string) => LOCALIZED.passwordReset[loc(locale)],
	/** AUTH-010 e-mail link: exchanged by the web server for a reset session, then redirected. */
	passwordResetLink: (locale: string, token: string) =>
		`${LOCALIZED.passwordReset[loc(locale)]}/${segment(token)}`,
	/** Public volunteer application form of an event (V-06). */
	volunteering: (locale: string, slug: string) =>
		`${VOLUNTEERING[loc(locale)].base}/${segment(slug)}`,
	/** Instances of the Tauri app (docs/INSTANCES.md §5). */
	instances: (locale: string) => `/${loc(locale)}/instances`,
	/** "Mon bénévolat" of an event (V-15). */
	myVolunteering: (locale: string, slug: string) =>
		`${VOLUNTEERING[loc(locale)].base}/${segment(slug)}/${VOLUNTEERING[loc(locale)].me}`
};

/**
 * AUTH-011 (SPEC D-5): the reset link paths that carry a token, and the token-less page each one
 * redirects to once the web server has stored the token (`src/lib/server/auth/reset-session.ts`):
 * `/password/reset/{token}`, `/mot-de-passe/reinitialiser/{token}` (legacy routes) and the
 * `/{locale}/reset-password?token=` links sent by earlier versions of the rewrite. `token` is
 * `null` for `/{locale}/reset-password` without token (redirect only).
 */
export function resetLinkTarget(url: URL): { token: string | null; location: string } | null {
	for (const locale of ['fr', 'en'] as const) {
		const prefix = `${LOCALIZED.passwordReset[locale]}/`;
		if (url.pathname.startsWith(prefix) && url.pathname.length > prefix.length) {
			const raw = url.pathname.slice(prefix.length);
			if (raw.includes('/')) {
				return null;
			}
			try {
				return { token: decodeURIComponent(raw), location: paths.passwordReset(locale) };
			} catch {
				return { token: '', location: paths.passwordReset(locale) };
			}
		}
	}
	const legacy = /^\/(fr|en)\/reset-password\/?$/.exec(url.pathname);
	if (legacy) {
		return { token: url.searchParams.get('token'), location: paths.passwordReset(legacy[1]) };
	}
	return null;
}

/**
 * The same page in another locale, for the language switcher (legacy: same route with `_locale`
 * swapped). Unknown paths fall back to the home page of the target locale.
 */
export function switchLocalePath(pathname: string, search: string, target: string): string {
	const to = loc(target);
	const query = search && search !== '?' ? (search.startsWith('?') ? search : `?${search}`) : '';
	// Volunteer pages first: their localised segments differ (`/fr/benevolat` ↔ `/en/volunteering`).
	const volunteering = VOLUNTEERING_PATH.exec(pathname);
	if (volunteering) {
		const slug = volunteering[1];
		const path = volunteering[2]
			? `${VOLUNTEERING[to].base}/${slug}/${VOLUNTEERING[to].me}`
			: `${VOLUNTEERING[to].base}/${slug}`;
		return `${path}${query}`;
	}
	const home = /^\/(fr|en)(\/.*)?$/.exec(pathname);
	if (home) {
		return `/${to}${home[2] ?? ''}${query}`;
	}
	// Longest prefixes first: `/inscription/activite` before `/inscription`.
	const prefixes = Object.values(LOCALIZED)
		.flatMap((variants) =>
			Object.values(variants).map((prefix) => ({ prefix, target: variants[to] }))
		)
		.sort((a, b) => b.prefix.length - a.prefix.length);
	for (const { prefix, target: replacement } of prefixes) {
		if (pathname === prefix || pathname.startsWith(`${prefix}/`)) {
			return `${replacement}${pathname.slice(prefix.length)}${query}`;
		}
	}
	return `/${to}`;
}

/**
 * Locale of a URL path, for the `lang` attribute of server-rendered and prerendered pages: the
 * `/fr…` / `/en…` prefix, else the localized legacy paths (`/evenement` → fr, `/event` → en),
 * else the default locale.
 */
export function pathLocale(pathname: string): Locale {
	return explicitPathLocale(pathname) ?? DEFAULT_LOCALE;
}

/** Locale written in a URL path (see `pathLocale`), `null` when the path does not tell. */
export function explicitPathLocale(pathname: string): Locale | null {
	const prefixed = /^\/(fr|en)(\/|$)/.exec(pathname);
	if (prefixed) {
		return prefixed[1] as Locale;
	}
	let best: { locale: Locale; length: number } | null = null;
	for (const variants of Object.values(LOCALIZED)) {
		for (const [locale, prefix] of Object.entries(variants) as [Locale, string][]) {
			const matches = pathname === prefix || pathname.startsWith(`${prefix}/`);
			if (matches && (!best || prefix.length > best.length)) {
				best = { locale, length: prefix.length };
			}
		}
	}
	return best?.locale ?? null;
}

/**
 * Validates a post-login redirection target (OQ-023, OQ-035: no open redirect). Only same-origin
 * absolute paths are accepted (`/event/x?y`), never `//host`, `/\host` or full URLs.
 */
export function safeRedirect(target: string | null | undefined): string | null {
	if (!target || typeof target !== 'string') {
		return null;
	}
	if (!target.startsWith('/') || target.startsWith('//') || target.startsWith('/\\')) {
		return null;
	}
	// Control characters could be used to smuggle a second URL.
	if (/[\u0000-\u001f\u007f]/.test(target)) {
		return null;
	}
	try {
		const url = new URL(target, 'http://localhost');
		if (url.origin !== 'http://localhost') {
			return null;
		}
		return `${url.pathname}${url.search}${url.hash}`;
	} catch {
		return null;
	}
}
