import { describe, expect, it } from 'vitest';
import { ApiError } from '#lib/api.ts';
import { translator } from '#lib/i18n/index.ts';
import { errorMessage } from './errors.ts';

const t = translator('en');

describe('errorMessage', () => {
	it('translates i18n keys sent by the backend', () => {
		expect(errorMessage(new ApiError('conflict', 'errors.delete_has_dependents', 409), t)).toBe(
			'This item cannot be deleted because other items depend on it.'
		);
	});

	it('hides technical messages behind the message of the error code', () => {
		expect(errorMessage(new ApiError('invalid_params', 'Invalid argument `x`', 400), t)).toBe(
			'Invalid request parameters.'
		);
		expect(errorMessage(new Error('boom'), t)).toBe('An unexpected error occurred.');
	});
});
