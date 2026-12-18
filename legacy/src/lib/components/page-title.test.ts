import { describe, expect, it } from 'vitest';
import { documentTitle } from './page-title.ts';

describe('documentTitle (Q-05)', () => {
	it('joins the non-empty parts, most specific first', () => {
		expect(documentTitle(['Modifier', 'CPC', null, ' ', 'Lieux', 'Conventionist'])).toBe(
			'Modifier · CPC · Lieux · Conventionist'
		);
		expect(documentTitle([undefined, 'Conventionist'])).toBe('Conventionist');
	});
});
