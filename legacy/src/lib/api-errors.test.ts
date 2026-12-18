import { afterEach, describe, expect, it, vi } from 'vitest';
import { api_call } from './api.ts';
import { errorMessage } from './errors.ts';
import { translator } from './i18n/index.ts';

describe('api_call web errors (REVIEW-1)', () => {
	afterEach(() => vi.unstubAllGlobals());

	it('turns an HTTP 413 into a translated payload_too_large error (F-06)', async () => {
		vi.stubGlobal(
			'fetch',
			vi.fn().mockResolvedValue(new Response('Payload Too Large', { status: 413 }))
		);
		const error = await api_call('update_venue', {}, 'web').catch((e: unknown) => e);
		expect(error).toMatchObject({ code: 'payload_too_large', status: 413 });
		expect(errorMessage(error, translator('en'))).toBe('The data sent is too large.');
	});

	it('translates too_many_requests (F-05)', async () => {
		vi.stubGlobal(
			'fetch',
			vi
				.fn()
				.mockResolvedValue(
					Response.json(
						{ error: { code: 'too_many_requests', message: 'errors.too_many_requests' } },
						{ status: 429 }
					)
				)
		);
		const error = await api_call('login', {}, 'web').catch((e: unknown) => e);
		expect(error).toMatchObject({ code: 'too_many_requests', status: 429 });
		expect(errorMessage(error, translator('fr'))).toMatch(/Trop de tentatives/);
	});
});

describe('ApiError blocking children (Q-23)', () => {
	it('keeps the `blocking` list of a delete conflict', async () => {
		const { toApiError } = await import('#lib/api.ts');
		const error = toApiError({
			code: 'conflict',
			message: 'errors.delete_has_dependents',
			blocking: [{ kind: 'time_slot', count: 2 }]
		});
		expect(error.blocking).toEqual([{ kind: 'time_slot', count: 2 }]);
		expect(toApiError({ code: 'not_found', message: 'errors.not_found' }).blocking).toEqual([]);
	});
});
