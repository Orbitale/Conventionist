import { describe, expect, it } from 'vitest';
import { listedNames } from './names.ts';

describe('listedNames (N-03)', () => {
	it('lists every name up to the maximum', () => {
		expect(
			listedNames(
				['a', 'b'],
				(id) => id.toUpperCase(),
				(n) => `+${n}`
			)
		).toEqual(['A', 'B']);
	});

	it('ends with one "more" line beyond the maximum', () => {
		const ids = Array.from({ length: 12 }, (_, i) => `i${i}`);
		const names = listedNames(
			ids,
			(id) => id,
			(n) => `+${n}`,
			10
		);
		expect(names).toHaveLength(10);
		expect(names.at(-1)).toBe('+3');
	});
});
