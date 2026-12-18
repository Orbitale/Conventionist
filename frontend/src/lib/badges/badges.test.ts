import { describe, expect, test } from 'vitest';
import { lineErrors, parsePasted, pasteProblem, readableOn } from './entries.ts';

describe('collage de noms (BADGE-03)', () => {
	test('point-virgule ou tabulation, lignes vides ignorées', () => {
		expect(parsePasted('Alix Roy ; Régie\r\n\n  Sacha\tPresse\tlocale\nCamille')).toEqual([
			{ name: 'Alix Roy', secondaryLine: 'Régie' },
			{ name: 'Sacha', secondaryLine: 'Presse locale' },
			{ name: 'Camille', secondaryLine: null }
		]);
		expect(parsePasted(' \n ; ')).toEqual([]);
	});

	test('la première ligne refusée est désignée', () => {
		expect(pasteProblem(parsePasted('Alix\n; sans nom'))).toEqual({ line: 2, code: 'name.blank' });
		expect(pasteProblem(parsePasted('x'.repeat(121)))).toEqual({ line: 1, code: 'text.too_long' });
		expect(pasteProblem(parsePasted('Alix'))).toBeUndefined();
	});
});

test('le rapport d’import garde la ligne et la colonne du fichier', () => {
	expect(
		lineErrors([
			{ propertyPath: 'file.lines[3].name', message: 'name.blank', code: 'name.blank' },
			{ propertyPath: 'file.lines[7]', message: 'csv.too_many_columns', code: '' },
			{ propertyPath: 'file', message: 'csv.empty', code: '' }
		])
	).toEqual([
		{ line: 3, column: 'name', code: 'name.blank' },
		{ line: 7, column: undefined, code: 'csv.too_many_columns' }
	]);
});

test.each([
	['#ffffff', '#000000'],
	['#f1c21b', '#000000'],
	['#000000', '#ffffff'],
	['#0043ce', '#ffffff']
])('texte lisible sur %s : %s', (color, text) => {
	expect(readableOn(color)).toBe(text);
});
