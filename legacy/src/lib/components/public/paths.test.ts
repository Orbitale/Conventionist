import { describe, expect, it } from 'vitest';
import {
	explicitPathLocale,
	pathLocale,
	paths,
	resetLinkTarget,
	safeRedirect,
	switchLocalePath
} from './paths.ts';

describe('public paths', () => {
	it('builds the localised legacy URLs', () => {
		expect(paths.home('fr')).toBe('/fr');
		expect(paths.event('fr', 'tdc-2025')).toBe('/evenement/tdc-2025');
		expect(paths.event('en', 'tdc-2025')).toBe('/event/tdc-2025');
		expect(paths.registerToActivity('fr', 'a1')).toBe('/inscription/activite/a1');
		expect(paths.submitActivityToSlot('en', 's1')).toBe('/register/slot/s1');
		expect(paths.register('fr')).toBe('/inscription');
		expect(paths.passwordRequest('en')).toBe('/password/request-reset');
		expect(paths.passwordReset('fr')).toBe('/mot-de-passe/reinitialiser');
		expect(paths.passwordResetLink('fr', 'tok')).toBe('/mot-de-passe/reinitialiser/tok');
		expect(paths.verifyEmail('en')).toBe('/verify-email');
		expect(paths.home('de')).toBe('/fr');
	});

	it('recognises the password reset links that carry a token (AUTH-011)', () => {
		const target = (href: string) => resetLinkTarget(new URL(href, 'https://x.test'));
		expect(target('/password/reset/abc%2Bd')).toEqual({
			token: 'abc+d',
			location: '/password/reset'
		});
		expect(target('/mot-de-passe/reinitialiser/tok')).toEqual({
			token: 'tok',
			location: '/mot-de-passe/reinitialiser'
		});
		expect(target('/fr/reset-password?token=tok')).toEqual({
			token: 'tok',
			location: '/mot-de-passe/reinitialiser'
		});
		expect(target('/en/reset-password')).toEqual({ token: null, location: '/password/reset' });
		expect(target('/password/reset')).toBeNull();
		expect(target('/password/reset/a/b')).toBeNull();
		expect(target('/password/request-reset')).toBeNull();
		expect(target('/de/reset-password?token=x')).toBeNull();
	});

	it('gives the locale of a path for the lang attribute', () => {
		expect(pathLocale('/en')).toBe('en');
		expect(pathLocale('/en/admin/venues')).toBe('en');
		expect(pathLocale('/fr')).toBe('fr');
		expect(pathLocale('/event/tdc-2025')).toBe('en');
		expect(pathLocale('/evenement/tdc-2025')).toBe('fr');
		expect(pathLocale('/register/activity/a1')).toBe('en');
		expect(pathLocale('/inscription')).toBe('fr');
		expect(pathLocale('/english')).toBe('fr');
		expect(pathLocale('/')).toBe('fr');
		// QUIRKS-2 N-10: the error page of an unknown URL needs to know whether the path tells.
		expect(explicitPathLocale('/en/zzz')).toBe('en');
		expect(explicitPathLocale('/evenement/nope')).toBe('fr');
		expect(explicitPathLocale('/zzz')).toBeNull();
	});

	it('adds a validated login target', () => {
		expect(paths.login('en')).toBe('/login');
		expect(paths.login('fr', '/evenement/x')).toBe('/connexion?target=%2Fevenement%2Fx');
		expect(paths.login('fr', 'https://evil.example')).toBe('/connexion');
	});

	it('switches the locale of the current page', () => {
		expect(switchLocalePath('/fr', '', 'en')).toBe('/en');
		expect(switchLocalePath('/evenement/tdc-2025', '', 'en')).toBe('/event/tdc-2025');
		expect(switchLocalePath('/register/activity/a1', '?x=1', 'fr')).toBe(
			'/inscription/activite/a1?x=1'
		);
		expect(switchLocalePath('/inscription', '', 'en')).toBe('/register');
		expect(switchLocalePath('/connexion', '?target=%2Fadmin', 'en')).toBe('/login?target=%2Fadmin');
		expect(switchLocalePath('/password/reset/tok', '', 'fr')).toBe(
			'/mot-de-passe/reinitialiser/tok'
		);
		expect(switchLocalePath('/unknown', '', 'en')).toBe('/en');
	});
});

describe('volunteer paths (docs/VOLUNTEERS.md C.4)', () => {
	it('builds the prefixed, localised volunteer URLs', () => {
		expect(paths.volunteering('fr', 'tdc')).toBe('/fr/benevolat/tdc');
		expect(paths.volunteering('en', 'tdc')).toBe('/en/volunteering/tdc');
		expect(paths.myVolunteering('fr', 'tdc')).toBe('/fr/benevolat/tdc/mon-espace');
		expect(paths.myVolunteering('en', 'a b')).toBe('/en/volunteering/a%20b/me');
		expect(paths.volunteering('de', 'tdc')).toBe('/fr/benevolat/tdc');
	});

	it('switches their locale segment by segment', () => {
		expect(switchLocalePath('/fr/benevolat/tdc', '', 'en')).toBe('/en/volunteering/tdc');
		expect(switchLocalePath('/en/volunteering/tdc/me', '?x=1', 'fr')).toBe(
			'/fr/benevolat/tdc/mon-espace?x=1'
		);
		expect(switchLocalePath('/fr/benevolat/tdc/mon-espace', '', 'fr')).toBe(
			'/fr/benevolat/tdc/mon-espace'
		);
		// Other prefixed paths keep the home rule.
		expect(switchLocalePath('/fr/benevolat', '', 'en')).toBe('/en/benevolat');
		expect(pathLocale('/en/volunteering/tdc')).toBe('en');
	});
});

describe('safeRedirect (OQ-023)', () => {
	it('accepts same-origin paths', () => {
		expect(safeRedirect('/admin')).toBe('/admin');
		expect(safeRedirect('/event/x?a=1#b')).toBe('/event/x?a=1#b');
	});

	it('rejects anything else', () => {
		for (const value of [
			null,
			undefined,
			'',
			'admin',
			'//evil.example',
			'/\\evil.example',
			'https://evil.example/x',
			'javascript:alert(1)',
			'/\u0000//evil'
		]) {
			expect(safeRedirect(value)).toBeNull();
		}
	});
});
