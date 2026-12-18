import { describe, expect, it } from 'vitest';
import { findPlace, planPath } from './place.ts';

const locations = [
	{ id: 'floor', parentId: null },
	{ id: 'hall', parentId: 'floor' },
	{ id: 'booth', parentId: 'hall' },
	{ id: 'garden', parentId: null }
];
const maps = [
	{ id: 'general', elements: [{ locationId: 'floor' }] },
	{ id: 'detail', elements: [{ locationId: 'hall' }] }
];

describe('situer un emplacement sur un plan (PUB-06, BEN-04, PROP-09)', () => {
	it('préfère l’emplacement lui-même, puis le plus proche qui le contient', () => {
		expect(findPlace(maps, locations, 'hall')).toMatchObject({ map: { id: 'detail' } });
		expect(findPlace(maps, locations, 'booth')).toMatchObject({
			map: { id: 'detail' },
			locationId: 'hall'
		});
	});
	it('ne rend rien hors des plans, ni sans fin sur un arbre en boucle', () => {
		expect(findPlace(maps, locations, 'garden')).toBeUndefined();
		// Programme non publié : l'arbre est inconnu, seul l'emplacement exact se trouve.
		expect(findPlace(maps, [], 'booth')).toBeUndefined();
		const loop = [
			{ id: 'a', parentId: 'b' },
			{ id: 'b', parentId: 'a' }
		];
		expect(findPlace(maps, loop, 'a')).toBeUndefined();
	});
	it('mène à la page des plans, sur le bon plan', () => {
		expect(planPath('festival', 'detail', 'hall')).toBe(
			'/e/festival/maps?map=detail&location=hall'
		);
	});
});
