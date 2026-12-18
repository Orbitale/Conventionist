import { get } from 'svelte/store';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { locale, t } from './index.ts';
import { unlocalizedPageLocale } from './locales.ts';
import en from '#translations/en.json';
import fr from '#translations/fr.json';

function flatten(messages: Record<string, unknown>, prefix = ''): Map<string, string> {
	const keys = new Map<string, string>();
	for (const [key, value] of Object.entries(messages)) {
		if (value !== null && typeof value === 'object') {
			for (const [k, v] of flatten(value as Record<string, unknown>, `${prefix}${key}.`)) {
				keys.set(k, v);
			}
		} else {
			keys.set(`${prefix}${key}`, String(value));
		}
	}
	return keys;
}

function placeholders(message: string): string[] {
	return [...message.matchAll(/\{(\w+)\}/g)].map((match) => match[1]).sort();
}

describe('i18n', () => {
	beforeEach(() => {
		locale.set('fr');
	});

	it('translates in the current locale and switches locale', () => {
		expect(get(t)('common.save')).toBe('Enregistrer');
		locale.set('en');
		expect(get(t)('common.save')).toBe('Save');
	});

	it('interpolates params', () => {
		expect(get(t)('crud.deleted', { name: 'CPC' })).toContain('CPC');
		expect(get(t)('crud.showing', { from: 1, to: 20, total: 42 })).toBe('1–20 sur 42');
	});

	it('falls back to the key when a translation is missing', () => {
		expect(get(t)('does.not.exist')).toBe('does.not.exist');
	});

	it('keeps the legacy translations', () => {
		expect(get(t)('validators.name_blank')).toBe('Veuillez entrer un nom');
		expect(get(t)('authentication.error.user_email_not_confirmed')).toContain('validée');
		locale.set('en');
		expect(get(t)('labels.event_venues')).toBe('Event venues');
	});
});

describe('locale files', () => {
	const enKeys = flatten(en);
	const frKeys = flatten(fr);

	it('contain every message key sent by the TS and Rust backends', async () => {
		const { readFileSync, readdirSync } = await import('node:fs');
		const { join } = await import('node:path');
		const files = (dir: string): string[] =>
			readdirSync(dir, { withFileTypes: true }).flatMap((entry) =>
				entry.isDirectory()
					? files(join(dir, entry.name))
					: /\.(ts|rs)$/.test(entry.name) &&
						  // permissions.{ts,rs}: permission names (`venue.create`) look like keys.
						  !/\.test\.ts$|^tests?\.rs$|^test_support\.rs$|^permissions\.(ts|rs)$/.test(entry.name)
						? [join(dir, entry.name)]
						: []
			);
		const sources = ['src/lib/backend', 'src/lib/server', 'src-tauri/src'].flatMap(files);
		const prefixes = Object.keys(en).join('|');
		const keyPattern = new RegExp(`['"\`]((?:${prefixes})(?:\\.[a-z_0-9]+)+)['"\`]`, 'g');
		// Permission names (`denyUnlessGranted(ctx, 'venue.create')`) look like keys but are not.
		const permissions = new Set(
			[
				...readFileSync('src/lib/backend/permissions.ts', 'utf8').matchAll(/'([a-z_]+\.[a-z_]+)'/g)
			].map((match) => match[1])
		);
		const used = new Set(
			sources.flatMap((file) =>
				[...readFileSync(file, 'utf8').matchAll(keyPattern)]
					.map((match) => match[1])
					.filter((key) => !permissions.has(key))
			)
		);
		// Keys built from an error code: `errors.${code}` (TS) / `format!("errors.{}", code)` (Rust).
		const { ERROR_STATUS } = await import('#lib/backend/errors.ts');
		for (const code of Object.keys(ERROR_STATUS)) used.add(`errors.${code}`);
		expect(used.size).toBeGreaterThan(50);
		const missing = [...used].filter((key) => !enKeys.has(key) || !frKeys.has(key)).sort();
		expect(missing).toEqual([]);
	});

	it('have the same keys', () => {
		const missingInFr = [...enKeys.keys()].filter((key) => !frKeys.has(key));
		const missingInEn = [...frKeys.keys()].filter((key) => !enKeys.has(key));
		expect({ missingInFr, missingInEn }).toEqual({ missingInFr: [], missingInEn: [] });
	});

	it('use the same placeholders in both languages', () => {
		const mismatches = [...enKeys]
			.filter(([key, value]) => frKeys.has(key))
			.filter(
				([key, value]) => placeholders(value).join() !== placeholders(frKeys.get(key)!).join()
			)
			.map(([key]) => key);
		expect(mismatches).toEqual([]);
	});

	it('have no placeholder message (no `__` prefix, no value equal to its key, Q-02)', () => {
		const placeholders = [...enKeys, ...frKeys].filter(
			([key, value]) => value.startsWith('__') || value === key
		);
		expect(placeholders).toEqual([]);
	});

	it('translate the "submit activity" accordion headers (Q-02)', () => {
		locale.set('en');
		expect(get(t)('event.activity.submit_activity.create_new_activity')).toBe(
			'Create a new activity'
		);
		expect(get(t)('event.activity.submit_activity.select_existing_activity')).toBe(
			'Select one of my activities'
		);
	});

	it('have no empty message', () => {
		const empty = [...enKeys, ...frKeys].filter(([, value]) => value.trim() === '');
		expect(empty).toEqual([]);
	});
});

describe('preferredLocale', () => {
	beforeEach(() => {
		const store = new Map<string, string>();
		vi.stubGlobal('localStorage', {
			getItem: (key: string) => store.get(key) ?? null,
			setItem: (key: string, value: string) => store.set(key, value),
			clear: () => store.clear()
		});
	});
	afterEach(() => vi.unstubAllGlobals());

	it('ignores the browser preference only after an explicit choice (Q-01)', async () => {
		const { chooseLocale, preferredLocale, LOCALE_STORAGE_KEY } = await import('./index.ts');
		// The initial default is never persisted: the browser preference wins on a first visit.
		locale.set('fr');
		expect(localStorage.getItem(LOCALE_STORAGE_KEY)).toBeNull();
		expect(preferredLocale(['en-US'])).toBe('en');
		// Value written by earlier versions for every visitor: ignored.
		localStorage.setItem('conventionist:locale', 'fr');
		expect(preferredLocale(['en-US'])).toBe('en');
		chooseLocale('fr');
		expect(get(locale)).toBe('fr');
		expect(preferredLocale(['en-US'])).toBe('fr');
		chooseLocale('xx');
		expect(localStorage.getItem(LOCALE_STORAGE_KEY)).toBe('fr');
	});

	it('picks the first supported browser language, else the default one', async () => {
		const { preferredLocale } = await import('./index.ts');
		expect(preferredLocale(['de-DE', 'en-GB', 'fr'])).toBe('en');
		expect(preferredLocale(['de'])).toBe('fr');
		expect(preferredLocale([])).toBe('fr');
	});
});

describe('unlocalizedPageLocale (BR-048, AUTH-012, pages without URL locale)', () => {
	it('uses the web user locale, else the fallback (no ?lang=, SPEC D-6)', () => {
		expect(unlocalizedPageLocale('en', 'web', 'fr')).toBe('en');
		expect(unlocalizedPageLocale('en', 'tauri', 'fr')).toBe('fr');
		expect(unlocalizedPageLocale('en', 'demo', 'fr')).toBe('fr');
		expect(unlocalizedPageLocale('xx', 'web', 'en')).toBe('en');
		expect(unlocalizedPageLocale(null, 'web', 'fr')).toBe('fr');
	});
});
