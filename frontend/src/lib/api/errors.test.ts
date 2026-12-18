import { describe, expect, it } from 'vitest';
import {
	api,
	ApiError,
	BadRequestError,
	ConflictError,
	describeError,
	errorFromResponse,
	ForbiddenError,
	NetworkError,
	NotFoundError,
	OfflineError,
	RateLimitError,
	StaleObjectError,
	UnauthorizedError,
	ValidationError
} from './errors.ts';

describe('erreurs typées (problem+json)', () => {
	it('422 : violations avec chemin de champ et code stable', () => {
		const error = errorFromResponse(422, {
			status: 422,
			violations: [
				{ propertyPath: 'name', code: 'is_blank', message: 'This value should not be blank.' },
				{ propertyPath: 'slots[2].startsAt', code: 'slot_past', message: 'Past' },
				'pas un objet'
			]
		});

		expect(error).toBeInstanceOf(ValidationError);
		expect((error as ValidationError).violations).toEqual([
			{ propertyPath: 'name', code: 'is_blank', message: 'This value should not be blank.' },
			{ propertyPath: 'slots[2].startsAt', code: 'slot_past', message: 'Past' }
		]);
	});

	it('409 : conflit métier avec code et données', () => {
		const error = errorFromResponse(409, {
			code: 'has_dependents',
			blockers: ['Séance A']
		});

		expect(error).toBeInstanceOf(ConflictError);
		expect(error).not.toBeInstanceOf(StaleObjectError);
		expect(error.code).toBe('has_dependents');
		expect((error as ConflictError).data).toMatchObject({ blockers: ['Séance A'] });
		expect(describeError(error)).toEqual({ key: 'errors.conflict.has_dependents' });
	});

	it('409 stale_object : verrou optimiste, avec la version courante', () => {
		const error = errorFromResponse(409, { code: 'stale_object', currentVersion: 7 });

		expect(error).toBeInstanceOf(StaleObjectError);
		expect((error as StaleObjectError).currentVersion).toBe(7);
		expect(describeError(error)).toEqual({ key: 'errors.staleObject' });
	});

	it('401, 403, 404, 410, 400 et 5xx ont chacun leur type', () => {
		expect(errorFromResponse(401, {})).toBeInstanceOf(UnauthorizedError);
		expect(errorFromResponse(403, {})).toBeInstanceOf(ForbiddenError);
		expect(errorFromResponse(404, {})).toBeInstanceOf(NotFoundError);
		expect(errorFromResponse(410, {})).toBeInstanceOf(NotFoundError);
		expect(errorFromResponse(400, { code: 'unknown_field' })).toBeInstanceOf(BadRequestError);
		const server = errorFromResponse(503, undefined);
		expect(server).toBeInstanceOf(ApiError);
		expect(describeError(server)).toEqual({ key: 'errors.server' });
	});

	it('403 reauthentication_required est reconnu', () => {
		const error = errorFromResponse(403, { code: 'reauthentication_required' }) as ForbiddenError;

		expect(error.reauthenticationRequired).toBe(true);
		expect(describeError(error)).toEqual({ key: 'errors.reauthentication' });
		expect((errorFromResponse(403, {}) as ForbiddenError).reauthenticationRequired).toBe(false);
	});

	it('429 : Retry-After en secondes ou en date', () => {
		const seconds = errorFromResponse(429, {}, new Headers({ 'Retry-After': '120' }));
		expect(seconds).toBeInstanceOf(RateLimitError);
		expect((seconds as RateLimitError).retryAfterSeconds).toBe(120);
		expect(describeError(seconds)).toEqual({
			key: 'errors.rateLimitedRetry',
			values: { minutes: 2 }
		});

		const now = Date.UTC(2027, 0, 1, 12, 0, 0);
		const dated = errorFromResponse(
			429,
			{},
			new Headers({ 'Retry-After': new Date(now + 30_000).toUTCString() }),
			now
		) as RateLimitError;
		expect(dated.retryAfterSeconds).toBe(30);

		expect(describeError(errorFromResponse(429, {}))).toEqual({ key: 'errors.rateLimited' });
	});

	it('un corps binaire ou absent ne casse pas la construction de l’erreur', () => {
		const error = errorFromResponse(500, new Blob(['x']));
		expect(error.problem).toEqual({ status: 500 });
		expect(error.message).toBe('HTTP 500');
	});

	it('api() rend la donnée d’un succès et lève l’erreur typée sinon', async () => {
		const ok = Promise.resolve({
			status: 200 as const,
			data: { name: 'x' },
			headers: new Headers()
		});
		await expect(api(ok)).resolves.toEqual({ name: 'x' });

		const missing = Promise.resolve({ status: 404, data: { status: 404 }, headers: new Headers() });
		await expect(api(missing)).rejects.toBeInstanceOf(NotFoundError);

		await expect(api(Promise.reject(new OfflineError('write')))).rejects.toBeInstanceOf(
			OfflineError
		);
	});

	it('décrit les erreurs sans réponse', () => {
		expect(describeError(new OfflineError('write'))).toEqual({ key: 'errors.offlineWrite' });
		expect(describeError(new OfflineError('not-cached'))).toEqual({
			key: 'errors.offlineUnavailable'
		});
		expect(describeError(new NetworkError('x'))).toEqual({ key: 'errors.network' });
		expect(describeError(new Error('x'))).toEqual({ key: 'errors.unknown' });
	});
});
