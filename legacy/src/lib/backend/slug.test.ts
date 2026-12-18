import { describe, expect, it } from 'vitest';
import { slugify, uniqueSlug } from './slug.ts';

describe('slugify (BR-005)', () => {
	it.each([
		['TDC 2025', 'tdc-2025'],
		['Custom event', 'custom-event'],
		['  Évènement à Noël !  ', 'evenement-a-noel'],
		['Cœur & Æther', 'coeur-aether'],
		['***', 'n-a']
	])('%s → %s', (name, slug) => {
		expect(slugify(name)).toBe(slug);
	});

	it('suffixes -1, -2... on collision', async () => {
		const taken = new Set(['tdc', 'tdc-1']);
		expect(await uniqueSlug('tdc', async (s) => taken.has(s))).toBe('tdc-2');
		expect(await uniqueSlug('other', async (s) => taken.has(s))).toBe('other');
	});
});
