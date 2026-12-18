import { describe, expect, it } from 'vitest';
import { plural } from './plural.ts';

describe('plural', () => {
	const message = '{0}(… none)|{1}(… one more)|[2,Inf](… {count} more)';

	it('picks the Symfony interval variant', () => {
		expect(plural(message, 0)).toBe('(… none)');
		expect(plural(message, 1)).toBe('(… one more)');
		expect(plural(message, 7)).toBe('(… {count} more)');
	});

	it('returns plain messages unchanged', () => {
		expect(plural('hello', 3)).toBe('hello');
	});
});
