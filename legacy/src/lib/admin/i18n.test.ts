import { describe, expect, it } from 'vitest';
import { ADMIN_DICTIONARIES, flattenMessages } from './i18n.ts';

describe('SvelteAdmin dictionaries', () => {
	it('flattens nested messages', () => {
		expect(flattenMessages({ a: { b: 'x', c: { d: 'y' } }, e: 'z' })).toEqual({
			'a.b': 'x',
			'a.c.d': 'y',
			e: 'z'
		});
	});

	it('registers the Conventionist keys of both locales', () => {
		expect(ADMIN_DICTIONARIES.en['labels.events']).toBeTruthy();
		expect(Object.keys(ADMIN_DICTIONARIES.fr).sort()).toEqual(
			Object.keys(ADMIN_DICTIONARIES.en).sort()
		);
	});
});
