import { get } from 'svelte/store';
import { _, addMessages, init, locale as currentLocale } from 'svelte-i18n';
import { withoutToken } from '#lib/site/link-token.ts';

/**
 * Traductions FR/EN (docs/ARCHITECTURE.md §6.2) : un fichier par domaine,
 * `src/lib/i18n/{fr,en}/<domaine>.json`, chargé par glob. Les clés sont préfixées par le nom du
 * domaine : la clé `title` de `common.json` se lit `common.title`.
 *
 * La langue est dans l'URL (`/{locale}/…`, FS PUB-11, DEC-07) ; les chemins ne sont pas traduits.
 */
export const LOCALES = ['fr', 'en'] as const;
export type Locale = (typeof LOCALES)[number];
export const DEFAULT_LOCALE: Locale = 'fr';

export function isLocale(value: string): value is Locale {
	return (LOCALES as readonly string[]).includes(value);
}

type Messages = { [key: string]: string | Messages };

const modules = import.meta.glob<Messages>('./*/*.json', { eager: true, import: 'default' });

/** Dictionnaires par langue puis par domaine : `{ fr: { common: {…} }, en: {…} }`. */
export function dictionaries(): Record<Locale, Record<string, Messages>> {
	const result: Record<Locale, Record<string, Messages>> = { fr: {}, en: {} };
	for (const [path, messages] of Object.entries(modules)) {
		const match = /^\.\/([^/]+)\/([^/]+)\.json$/.exec(path);
		const [, locale, domain] = match ?? [];
		if (locale && domain && isLocale(locale)) {
			result[locale][domain] = messages;
		}
	}
	return result;
}

let initialised = false;

/** Initialise svelte-i18n au premier appel, puis change seulement la langue courante. */
export function setupI18n(locale: Locale): void {
	if (!initialised) {
		for (const [dictionaryLocale, domains] of Object.entries(dictionaries())) {
			addMessages(dictionaryLocale, domains);
		}
		void init({ fallbackLocale: DEFAULT_LOCALE, initialLocale: locale });
		initialised = true;
		return;
	}
	void currentLocale.set(locale);
}

/** Traduction hors composant (services, messages d'erreur). Dans un composant : `$_('clé')`. */
export function translate(key: string, values?: Record<string, string | number>): string {
	return get(_)(key, values ? { values } : undefined);
}

/** Traduction d'une clé qui peut manquer (codes d'erreur de l'API) : `fallback` à défaut. */
export function translateOr(
	key: string,
	fallback: string,
	values?: Record<string, string | number>
): string {
	return get(_)(key, { default: fallback, ...(values ? { values } : {}) });
}

/** Première langue de la liste (du navigateur, de l'instance…) que le site propose. */
export function matchLocale(languages: readonly string[]): Locale | undefined {
	for (const language of languages) {
		const short = language.toLowerCase().split('-')[0] ?? '';
		if (isLocale(short)) return short;
	}
	return undefined;
}

/** Langue préférée du navigateur parmi celles du site. */
export function preferredLocale(languages: readonly string[]): Locale {
	return matchLocale(languages) ?? DEFAULT_LOCALE;
}

/**
 * Langue d'une URL sans préfixe (FS PUB-11) : celle du compte, sinon le choix mémorisé sur cet
 * appareil, sinon celle du navigateur, sinon celle de l'instance.
 */
export function chooseLocale(sources: {
	account?: string | null;
	stored?: string | null;
	browser?: readonly string[];
	instance?: readonly string[];
}): Locale {
	return (
		matchLocale(sources.account ? [sources.account] : []) ??
		matchLocale(sources.stored ? [sources.stored] : []) ??
		matchLocale(sources.browser ?? []) ??
		matchLocale(sources.instance ?? []) ??
		DEFAULT_LOCALE
	);
}

const LOCALE_KEY = 'conventionist:locale';

/** Mémorise la langue choisie dans l'URL ou par le sélecteur (FS PUB-11 « mémorisée »). */
export function rememberLocale(locale: Locale): void {
	try {
		globalThis.localStorage?.setItem(LOCALE_KEY, locale);
	} catch {
		// Stockage indisponible : la langue reste portée par l'URL.
	}
}

export function storedLocale(): string | null {
	try {
		return globalThis.localStorage?.getItem(LOCALE_KEY) ?? null;
	} catch {
		return null;
	}
}

/** `/manage/venues` → `/fr/manage/venues` ; `/` → `/fr`. */
export function localizePath(locale: string, path: string): string {
	const clean = path.startsWith('/') ? path : `/${path}`;
	return clean === '/' ? `/${locale}` : `/${locale}${clean}`;
}

/** Sépare le préfixe de langue du reste du chemin : `/fr/a/b` → `{ locale: 'fr', path: '/a/b' }`. */
export function splitLocale(pathname: string): { locale: Locale | undefined; path: string } {
	const [, first = '', ...rest] = pathname.split('/');
	if (isLocale(first)) return { locale: first, path: `/${rest.join('/')}` };
	return { locale: undefined, path: pathname === '' ? '/' : pathname };
}

/**
 * La même page dans une autre langue : chemin, paramètres et ancre conservés (FS PUB-11). Le jeton
 * d'un lien signé, retiré de la barre d'adresse mais encore dans `page.url`, n'y revient pas (SEC-17).
 */
export function switchLocalePath(
	url: Pick<URL, 'pathname' | 'search' | 'hash'>,
	target: Locale
): string {
	const { path } = splitLocale(url.pathname);
	return localizePath(target, path) + url.search + withoutToken(url.hash);
}
