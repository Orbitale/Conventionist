import { describe, expect, it, vi } from 'vitest';
import { api_call, ApiError } from '#lib/api.ts';
import { loadOr404 } from './preload.ts';

vi.mock('$app/env', () => ({ browser: true, building: false }));
vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));

describe('loadOr404 (Q-04)', () => {
	it('returns the data of an existing item', async () => {
		vi.mocked(api_call).mockResolvedValueOnce({ slug: 'tdc' });
		await expect(loadOr404('get_public_event', { slug: 'tdc' })).resolves.toEqual({ slug: 'tdc' });
	});

	it('renders the 404 page for an unknown item', async () => {
		vi.mocked(api_call).mockRejectedValueOnce(new ApiError('not_found', 'errors.not_found', 404));
		await expect(loadOr404('get_public_event', { slug: 'nope' })).rejects.toMatchObject({
			status: 404
		});
	});

	it('leaves other errors to the page', async () => {
		vi.mocked(api_call).mockRejectedValueOnce(new ApiError('network', 'errors.network', 0));
		await expect(loadOr404('get_public_event', { slug: 'x' })).resolves.toBeNull();
	});
});
