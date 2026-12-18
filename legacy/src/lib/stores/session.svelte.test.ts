import { describe, expect, it, vi } from 'vitest';
import { api_call } from '#lib/api.ts';
import { ADMIN } from '#lib/components/testing/fixtures.ts';
import { loadSession, seedSession, session } from './session.svelte.ts';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));

describe('seedSession (QUIRKS-2 Q-35)', () => {
	it('uses the user resolved by the server without asking the backend again', async () => {
		seedSession(ADMIN);
		expect(session).toMatchObject({ user: ADMIN, loaded: true });
		await expect(loadSession()).resolves.toEqual(ADMIN);
		expect(api_call).not.toHaveBeenCalled();
	});

	it('resets the store when the user is unknown', () => {
		seedSession(ADMIN);
		seedSession(undefined);
		expect(session).toMatchObject({ user: null, loaded: false });
		seedSession(null);
		expect(session).toMatchObject({ user: null, loaded: true });
	});
});
