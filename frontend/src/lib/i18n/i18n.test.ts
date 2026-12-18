import { describe, expect, it } from 'vitest';
import {
	chooseLocale,
	dictionaries,
	isLocale,
	LOCALES,
	localizePath,
	matchLocale,
	preferredLocale,
	splitLocale,
	switchLocalePath
} from './index.ts';

type Messages = { [key: string]: string | Messages };

function keysOf(messages: Messages, prefix = ''): string[] {
	return Object.entries(messages)
		.flatMap(([key, value]) =>
			typeof value === 'string' ? [prefix + key] : keysOf(value, `${prefix}${key}.`)
		)
		.sort();
}

function leaves(messages: Messages, prefix = ''): Array<[string, string]> {
	return Object.entries(messages).flatMap(([key, value]) =>
		typeof value === 'string'
			? [[prefix + key, value] as [string, string]]
			: leaves(value, `${prefix}${key}.`)
	);
}

describe('traductions', () => {
	it('ont exactement les mêmes clés en français et en anglais', () => {
		const { fr, en } = dictionaries();

		expect(Object.keys(fr).length).toBeGreaterThan(0);
		expect(keysOf(en)).toEqual(keysOf(fr));
	});

	it('ont les mêmes variables dans les deux langues, et aucun texte vide', () => {
		const { fr, en } = dictionaries();
		const english = new Map(leaves(en));
		const variables = (text: string) =>
			[...text.matchAll(/\{\s*([a-zA-Z]+)\s*[,}]/g)].map((match) => match[1]).sort();

		for (const [key, text] of leaves(fr)) {
			expect(text.trim(), key).not.toBe('');
			expect(variables(english.get(key) ?? ''), key).toEqual(variables(text));
		}
	});

	it("n'utilisent pas l'apostrophe droite, qui est un caractère d'échappement ICU", () => {
		const { fr, en } = dictionaries();
		for (const [key, text] of [...leaves(fr), ...leaves(en)]) {
			expect(text.includes("'"), key).toBe(false);
		}
	});
});

describe('langue', () => {
	it('choisit la langue du navigateur parmi celles du site', () => {
		expect(preferredLocale(['en-GB', 'fr'])).toBe('en');
		expect(preferredLocale(['de-DE', 'fr-FR'])).toBe('fr');
		expect(preferredLocale(['de'])).toBe('fr');
		expect(LOCALES.every(isLocale)).toBe(true);
		expect(isLocale('de')).toBe(false);
		expect(matchLocale(['de'])).toBeUndefined();
	});

	it('une URL sans préfixe suit le compte, puis le choix mémorisé, le navigateur, l’instance (PUB-11)', () => {
		const all = { account: 'en', stored: 'fr', browser: ['fr-FR'], instance: ['fr'] };
		expect(chooseLocale(all)).toBe('en');
		expect(chooseLocale({ ...all, account: null })).toBe('fr');
		expect(chooseLocale({ browser: ['en-US', 'fr'], instance: ['fr'] })).toBe('en');
		expect(chooseLocale({ browser: ['de-DE'], instance: ['en', 'fr'] })).toBe('en');
		expect(chooseLocale({ account: 'de', stored: 'xx', browser: ['es'], instance: [] })).toBe('fr');
		expect(chooseLocale({})).toBe('fr');
	});

	it('préfixe et sépare les chemins', () => {
		expect(localizePath('fr', '/')).toBe('/fr');
		expect(localizePath('en', '/manage/venues')).toBe('/en/manage/venues');
		expect(localizePath('en', 'account')).toBe('/en/account');
		expect(splitLocale('/fr')).toEqual({ locale: 'fr', path: '/' });
		expect(splitLocale('/en/manage/x')).toEqual({ locale: 'en', path: '/manage/x' });
		expect(splitLocale('/manage/x')).toEqual({ locale: undefined, path: '/manage/x' });
		expect(splitLocale('/french/x')).toEqual({ locale: undefined, path: '/french/x' });
	});

	it('change de langue en restant sur la même page, paramètres et ancre compris', () => {
		const url = new URL('https://asso.test/fr/manage/_kit?q=salle&page=2#liste');
		expect(switchLocalePath(url, 'en')).toBe('/en/manage/_kit?q=salle&page=2#liste');
		expect(switchLocalePath(new URL('https://asso.test/fr'), 'en')).toBe('/en');
		expect(switchLocalePath(new URL('https://asso.test/en/account'), 'fr')).toBe('/fr/account');
	});
});
