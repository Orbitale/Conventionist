import { describe, expect, it } from 'vitest';
import { supervise, type Supervised } from './supervision.ts';

const item = (name: string, activeManagers: number): Supervised => ({
	id: name,
	name,
	details: [],
	activeManagers,
	to: '',
	managersTo: ''
});
const items = [item('Salon', 1), item('Été du jeu', 2), item('Marché', 0)];
const names = (search = '', orphansOnly = false) =>
	supervise(items, { search, orphansOnly }).map(({ name }) => name);

describe('supervision (INST-06)', () => {
	it('montre d’abord ce qui n’a plus de gestionnaire actif', () => {
		expect(names()).toEqual(['Marché', 'Été du jeu', 'Salon']);
		expect(names('', true)).toEqual(['Marché']);
	});

	it('cherche sans accent ni casse', () => {
		expect(names('ETE')).toEqual(['Été du jeu']);
		expect(names('absent')).toEqual([]);
	});
});
