import { defineParams } from '@sveltejs/kit/params';
import { ADMIN_OPERATIONS } from '#lib/admin/operations.ts';
import { isLocale } from '#lib/i18n/locales.ts';

/**
 * Route param matchers: `[locale=locale]`, and `[operation=operation]` (back-office operations,
 * so that `/{crud}/{operation}/{id}` never collides with the `/{crud}/{id}/edit` URLs of the
 * earlier admin).
 */
export const params = defineParams({
	locale: (param) => (isLocale(param) ? param : undefined),
	operation: (param) =>
		(ADMIN_OPERATIONS as readonly string[]).includes(param) ? param : undefined
});
