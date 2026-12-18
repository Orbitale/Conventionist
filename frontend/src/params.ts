import { defineParams } from '@sveltejs/kit/params';
import { isLocale } from '#lib/i18n/index.ts';

export const params = defineParams({
	/** Préfixe de langue des URL : `/{locale}/…` (FS DEC-07). */
	locale: (param) => (isLocale(param) ? param : undefined)
});
