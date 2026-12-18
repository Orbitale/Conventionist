import { describe, expect, it } from 'vitest';
import { errorFromResponse } from '#lib/api/errors.ts';
import { blockersOf, numberTakenOwner, parseBlockers } from './conflicts.ts';

describe('données des conflits 409', () => {
	it('lit la liste de ce qui bloque et le nombre d’éléments non lisibles (SEC-21)', () => {
		expect(
			parseBlockers({
				blockers: [
					{ code: 'time_slot', objectType: 'time_slot', objectId: null, label: 'Samedi 10:00' },
					{ objectType: 'map', label: 'Plan général' },
					{ objectType: 'map' }
				],
				hiddenCount: 2
			})
		).toEqual({
			items: [
				{ label: 'Samedi 10:00', objectType: 'time_slot' },
				{ label: 'Plan général', objectType: 'map' }
			],
			hiddenCount: 2
		});
	});

	it('tolère d’autres formes : liste nue, chaînes, autres noms de champ', () => {
		expect(parseBlockers(['Séance A']).items).toEqual([
			{ label: 'Séance A', objectType: undefined }
		]);
		expect(parseBlockers({ dependents: [{ name: 'Plan B', type: 'map' }], others: 3 })).toEqual({
			items: [{ label: 'Plan B', objectType: 'map' }],
			hiddenCount: 3
		});
		expect(parseBlockers(undefined)).toEqual({ items: [], hiddenCount: 0 });
		expect(parseBlockers('texte')).toEqual({ items: [], hiddenCount: 0 });
	});

	it('ramène les types à une seule forme', () => {
		const types = ['Proposal', 'TimeSlot', 'time_slot'].map(
			(objectType) => parseBlockers([{ objectType, label: 'x' }]).items[0]?.objectType
		);
		expect(types).toEqual(['proposal', 'time_slot', 'time_slot']);
	});

	it('ne lit les blocages que du code attendu', () => {
		const conflict = errorFromResponse(409, {
			code: 'has_dependents',
			blockers: [{ label: 'Plan général' }]
		});
		expect(blockersOf(conflict)?.items).toHaveLength(1);
		expect(blockersOf(errorFromResponse(409, { code: 'stale_object' }))).toBeUndefined();
		expect(blockersOf(new Error('autre'))).toBeUndefined();
	});

	it('lit l’élément qui porte déjà un numéro (PLAN-08)', () => {
		const flat = errorFromResponse(409, {
			code: 'number_taken',
			elementId: 'e7',
			number: 7,
			locationFullName: 'Stand B'
		});
		expect(numberTakenOwner(flat)).toEqual({ elementId: 'e7', name: 'Stand B' });
		const nested = errorFromResponse(409, {
			code: 'number_taken',
			element: { id: 'e7', fullName: 'Stand B' }
		});
		expect(numberTakenOwner(nested)).toEqual({ elementId: 'e7', name: 'Stand B' });
		expect(numberTakenOwner(errorFromResponse(409, { code: 'number_taken' }))).toEqual({
			elementId: undefined,
			name: undefined
		});
		expect(numberTakenOwner(errorFromResponse(409, { code: 'has_dependents' }))).toBeUndefined();
	});
});
