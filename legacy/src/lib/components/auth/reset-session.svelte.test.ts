import { describe, expect, it, vi } from 'vitest';
import { api_call, ApiError } from '#lib/api.ts';
import { requireResetSession } from './reset-session.ts';

vi.mock('$app/env', () => ({ browser: true, building: false }));
vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	APP_TARGET: 'web',
	api_call: vi.fn()
}));

async function redirectOf(error: ApiError): Promise<unknown> {
	vi.mocked(api_call).mockRejectedValueOnce(error);
	return requireResetSession('fr').then(
		() => null,
		(thrown: unknown) => thrown
	);
}

describe('requireResetSession (AUTH-011, Q-09)', () => {
	it('sends unusable links back to the request page with the reason in the URL', async () => {
		expect(
			await redirectOf(new ApiError('validation_failed', 'validators.token_invalid', 422))
		).toMatchObject({
			status: 307,
			location: '/mot-de-passe/demande-reinitialisation?error=invalid'
		});
		expect(
			await redirectOf(new ApiError('not_found', 'password_reset.no_session', 404))
		).toMatchObject({
			status: 307,
			location: '/mot-de-passe/demande-reinitialisation?error=no_session'
		});
	});

	it('lets a valid reset session through', async () => {
		vi.mocked(api_call).mockResolvedValueOnce(null);
		await expect(requireResetSession('fr')).resolves.toBeUndefined();
	});
});
