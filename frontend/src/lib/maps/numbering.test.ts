import { describe, expect, it } from 'vitest';
import {
	byNumber,
	checkNumber,
	duplicateNumbers,
	numberOwner,
	smallestFreeNumber
} from './numbering.ts';

const elements = [
	{ id: 'a', number: 1 },
	{ id: 'b', number: 2 },
	{ id: 'c', number: 4 },
	{ id: 'd', number: 7 }
];

describe('numérotation côté client', () => {
	it('propose le plus petit numéro libre (PLAN-06)', () => {
		expect(smallestFreeNumber([])).toBe(1);
		expect(smallestFreeNumber(elements)).toBe(3);
		expect(smallestFreeNumber([{ number: 1 }, { number: 2 }, { number: 3 }])).toBe(4);
		expect(smallestFreeNumber([{ number: 2 }])).toBe(1);
	});

	it('trouve le porteur d’un numéro, sauf l’élément lui-même', () => {
		expect(numberOwner(elements, 4)?.id).toBe('c');
		expect(numberOwner(elements, 4, 'c')).toBeUndefined();
		expect(numberOwner(elements, 9)).toBeUndefined();
	});

	it('contrôle une saisie : entier de 1 à 9999 (PLAN-08)', () => {
		expect(checkNumber('', elements, 'a')).toEqual({ status: 'invalid' });
		expect(checkNumber('3,5', elements, 'a')).toEqual({ status: 'invalid' });
		expect(checkNumber('-2', elements, 'a')).toEqual({ status: 'invalid' });
		expect(checkNumber('0', elements, 'a')).toEqual({ status: 'out_of_range' });
		expect(checkNumber('10000', elements, 'a')).toEqual({ status: 'out_of_range' });
		expect(checkNumber(' 9999 ', elements, 'a')).toEqual({ status: 'ok', number: 9999 });
		expect(checkNumber(3, elements, 'a')).toEqual({ status: 'ok', number: 3 });
	});

	it('refuse un doublon et nomme l’élément qui porte le numéro', () => {
		expect(checkNumber('7', elements, 'a')).toEqual({ status: 'taken', number: 7, ownerId: 'd' });
		expect(checkNumber('1', elements, 'a')).toEqual({ status: 'unchanged', number: 1 });
	});

	it('détecte les doublons et trie par numéro', () => {
		expect(duplicateNumbers(elements)).toEqual([]);
		expect(duplicateNumbers([...elements, { number: 4 }, { number: 1 }])).toEqual([1, 4]);
		expect(
			byNumber([elements[3], elements[0], elements[2]].map((e) => e!)).map((e) => e.id)
		).toEqual(['a', 'c', 'd']);
	});
});
