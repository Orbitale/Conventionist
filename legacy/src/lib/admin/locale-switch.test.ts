import { describe, expect, it } from 'vitest';
import { isLocaleSwitch } from './locale-switch.ts';

describe('isLocaleSwitch', () => {
	const end = (
		path: string,
		params: Record<string, string>,
		id = '/[locale=locale]/admin/x/[id]'
	) => ({
		route: { id },
		params,
		url: new URL(`http://localhost${path}`)
	});

	it('is true for the same route in another locale only', () => {
		expect(
			isLocaleSwitch(
				end('/en/admin/x/1', { locale: 'en', id: '1' }),
				end('/fr/admin/x/1', { locale: 'fr', id: '1' })
			)
		).toBe(true);
		expect(
			isLocaleSwitch(
				end('/en/admin/x/1', { locale: 'en', id: '1' }),
				end('/fr/admin/x/2', { locale: 'fr', id: '2' })
			)
		).toBe(false);
		expect(
			isLocaleSwitch(
				end('/en/admin/x/1', { locale: 'en', id: '1' }),
				end('/en/admin/x/1?a=1', { locale: 'en', id: '1' })
			)
		).toBe(false);
		expect(
			isLocaleSwitch(
				end('/en/admin/x/1', { locale: 'en', id: '1' }),
				end('/fr/admin/y', { locale: 'fr' }, '/y')
			)
		).toBe(false);
		expect(isLocaleSwitch(null, end('/fr/admin/x/1', { locale: 'fr', id: '1' }))).toBe(false);
	});
});
