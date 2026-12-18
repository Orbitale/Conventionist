import { describe, expect, it } from 'vitest';
import { withoutToken } from './url-token.ts';

describe('url tokens (F-17)', () => {
	it('removes the token from the URL', () => {
		expect(withoutToken(new URL('https://x.y/verify-email?token=abc&a=1')).href).toBe(
			'https://x.y/verify-email?a=1'
		);
	});
});
