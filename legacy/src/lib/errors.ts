import { ApiError } from '#lib/api.ts';
import type { Translate } from '#lib/i18n/index.ts';

/**
 * Translated message of any error thrown by `api_call`: the backend message when it is an i18n
 * key, the generic message of its code otherwise (technical messages are not shown to users).
 */
export function errorMessage(error: unknown, t: Translate): string {
	if (error instanceof ApiError) {
		const translated = t(error.message);
		return translated !== error.message ? translated : t(`errors.${error.code}`);
	}
	return t('errors.internal');
}
