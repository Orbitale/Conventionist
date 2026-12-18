import { ApiError } from '#lib/api.ts';
import { errorMessage } from '#lib/errors.ts';
import type { Translate } from '#lib/i18n/index.ts';

/**
 * Messages of a failed auth command for a global alert: the violations of fields the form does not
 * display (e.g. the generic `security.invalid_credentials` of `login`), else the error message.
 */
export function globalMessages(error: unknown, t: Translate, displayed: string[] = []): string[] {
	if (error instanceof ApiError && error.code === 'validation_failed') {
		const others = error.violations.filter(
			(violation) => !displayed.includes(violation.field) && violation.message.trim() !== ''
		);
		return others.map((violation) => t(violation.message, violation.params));
	}
	return error ? [errorMessage(error, t)] : [];
}
