import { writable, derived } from 'svelte/store';
import fr from '#translations/fr.json';
import en from '#translations/en.json';
import { plural } from '#lib/components/display/plural.ts';
import { DEFAULT_LOCALE, isLocale, LOCALES, type Locale } from './locales.ts';

type Messages = Record<string, unknown>;

const locales: Record<Locale, Messages> = { fr, en };

export { DEFAULT_LOCALE, isLocale, LOCALES };
export const availableLocales: readonly string[] = LOCALES;

/**
 * Storage key of the locale the user explicitly chose (language menu). Earlier versions stored
 * every locale change under `conventionist:locale`, including the initial default, which hid the
 * browser preference (QUIRKS-1 Q-01): that key is ignored on purpose.
 */
export const LOCALE_STORAGE_KEY = 'conventionist:locale-choice';

function storedLocale(): Locale | null {
	try {
		const stored = globalThis.localStorage?.getItem(LOCALE_STORAGE_KEY);
		return isLocale(stored) ? stored : null;
	} catch {
		return null;
	}
}

/** Current locale. Pages with a locale in their URL set it from the URL; it is never persisted. */
export const locale = writable<string>(storedLocale() ?? DEFAULT_LOCALE);

locale.subscribe((value) => {
	if (typeof document !== 'undefined') {
		document.documentElement.lang = value;
	}
});

/**
 * Explicit choice of the user (language menu): remembered for the pages without locale in their
 * URL (`/`, `/admin/...`), see `preferredLocale`.
 */
export function chooseLocale(value: string): void {
	if (rememberLocale(value)) {
		locale.set(value);
	}
}

/**
 * Stores an explicit locale choice without changing the page's locale: for a language link, whose
 * target page sets the locale itself once the navigation happened (QUIRKS-2 N-01: a cancelled
 * navigation must not leave an `/en` page in French). `false` for an unknown locale.
 */
export function rememberLocale(value: string): boolean {
	if (!isLocale(value)) {
		return false;
	}
	try {
		globalThis.localStorage?.setItem(LOCALE_STORAGE_KEY, value);
	} catch {
		// Storage unavailable (private mode): the choice only lasts for this page.
	}
	return true;
}

function resolve(obj: unknown, path: string): string {
	const keys = path.split('.');
	let current: unknown = obj;
	for (const key of keys) {
		if (current === null || current === undefined || typeof current !== 'object') {
			return path;
		}
		current = (current as Record<string, unknown>)[key];
	}
	return typeof current === 'string' ? current : path;
}

export type TranslateParams = Record<string, string | number>;
export type Translate = (key: string, params?: TranslateParams) => string;

export function translator(localeName: string): Translate {
	const messages = isLocale(localeName) ? locales[localeName] : locales[DEFAULT_LOCALE];
	const fallback = locales[DEFAULT_LOCALE];

	return (key: string, params?: TranslateParams): string => {
		let value = resolve(messages, key);
		if (value === key && messages !== fallback) {
			value = resolve(fallback, key);
		}
		if (params) {
			for (const [k, v] of Object.entries(params)) {
				value = value.replaceAll(`{${k}}`, String(v));
			}
		}
		return value;
	};
}

export const t = derived(locale, ($locale) => translator($locale));

export type TranslatePlural = (key: string, count: number, params?: TranslateParams) => string;

/**
 * Plural-aware translation: the message uses the Symfony interval syntax of the legacy
 * translations (`{0}none|{1}one item|]1,Inf[{count} items`), `{count}` is always available.
 */
export function pluralTranslator(translate: Translate): TranslatePlural {
	return (key, count, params) => plural(translate(key, { count, ...params }), count);
}

export const tn = derived(t, ($t) => pluralTranslator($t));

/**
 * Locale to redirect `/` to (legacy `IndexController::root`): the locale the user explicitly chose
 * (`chooseLocale`), else the first supported browser language, else the default locale (Q-01).
 */
export function preferredLocale(
	languages: readonly string[] = globalThis.navigator?.languages ?? []
): Locale {
	const stored = storedLocale();
	if (stored) {
		return stored;
	}
	for (const language of languages) {
		const short = language.toLowerCase().split('-')[0];
		if (isLocale(short)) {
			return short;
		}
	}
	return DEFAULT_LOCALE;
}
