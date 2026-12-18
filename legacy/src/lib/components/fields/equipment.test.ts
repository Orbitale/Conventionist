import { describe, expect, it } from 'vitest';
import { toEquipment, toRows } from './equipment.ts';

describe('equipment rows (BR-037)', () => {
	it('round-trips an equipment object', () => {
		expect(toRows({ table: 2, chairs: 6 })).toEqual([
			{ name: 'table', quantity: 2 },
			{ name: 'chairs', quantity: 6 }
		]);
		expect(toRows(null)).toEqual([]);
	});

	it('ignores empty names, trims and collapses duplicates', () => {
		expect(
			toEquipment([
				{ name: ' table ', quantity: 1 },
				{ name: '', quantity: 3 },
				{ name: 'table', quantity: 4 },
				{ name: 'chairs', quantity: null }
			])
		).toEqual({ table: 4, chairs: 0 });
	});
});
