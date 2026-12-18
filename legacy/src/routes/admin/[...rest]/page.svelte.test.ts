import { isRedirect } from '@sveltejs/kit';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api_call } from '#lib/api.ts';
import { loadSession } from '#lib/stores/session.svelte.ts';
import { load as rootLoad } from '../../+page.ts';
import { load } from './+page.ts';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	APP_TARGET: 'web',
	api_call: vi.fn()
}));

/** Runs a load function and returns the location of the redirect it throws. */
async function redirectOf(run: () => unknown): Promise<string> {
	try {
		await run();
	} catch (e) {
		if (isRedirect(e)) {
			return e.location;
		}
		throw e;
	}
	throw new Error('no redirect');
}

/** The logged-in user of the session (`current_user`). */
async function loggedInAs(locale: string | null) {
	vi.mocked(api_call).mockResolvedValue(locale ? { username: 'u', locale } : null);
	await loadSession(true);
}

const oldAdmin = (path: string) => {
	const url = new URL(path, 'http://localhost');
	const rest = url.pathname.replace(/^\/admin\/?/, '');
	return redirectOf(() => load({ params: { rest }, url } as unknown as Parameters<typeof load>[0]));
};
const root = (path: string) =>
	redirectOf(() =>
		rootLoad({ url: new URL(path, 'http://localhost') } as unknown as Parameters<
			typeof rootLoad
		>[0])
	);

describe('old /admin URLs (ADM-001, SPEC D-5)', () => {
	beforeEach(() => {
		localStorage.clear();
		vi.mocked(api_call).mockReset();
		// Browser preference (legacy: Accept-Language).
		vi.spyOn(navigator, 'languages', 'get').mockReturnValue(['fr-FR', 'en']);
	});

	it('redirect to /{locale}/admin/..., keeping the path and the query', async () => {
		await loggedInAs('en');
		expect(await oldAdmin('/admin')).toBe('/en/admin');
		expect(await oldAdmin('/admin/venues/v1/edit?x=1')).toBe('/en/admin/venues/v1/edit?x=1');
	});

	it('use the user locale, then the browser preference, and ignore ?lang= (SPEC D-6)', async () => {
		await loggedInAs('en');
		expect(await oldAdmin('/admin/events?lang=fr&page=2')).toBe('/en/admin/events?lang=fr&page=2');
		await loggedInAs(null);
		expect(await oldAdmin('/admin/events')).toBe('/fr/admin/events');
		localStorage.setItem('conventionist:locale-choice', 'en');
		expect(await oldAdmin('/admin/events')).toBe('/en/admin/events');
	});
});

describe('/ (PUB-001, legacy IndexController::root, SPEC D-5)', () => {
	beforeEach(() => {
		localStorage.clear();
		vi.mocked(api_call).mockReset();
		// Browser preference (legacy: Accept-Language).
		vi.spyOn(navigator, 'languages', 'get').mockReturnValue(['fr-FR', 'en']);
	});

	it("goes to the logged-in user's locale, else the browser preference", async () => {
		await loggedInAs('en');
		expect(await root('/')).toBe('/en');
		await loggedInAs(null);
		expect(await root('/')).toBe('/fr');
	});

	it('ignores ?lang= (SPEC D-6)', async () => {
		await loggedInAs('en');
		expect(await root('/?lang=fr')).toBe('/en');
		await loggedInAs(null);
		expect(await root('/?lang=en')).toBe('/fr');
	});
});
