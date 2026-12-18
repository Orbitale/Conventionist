import { describe, expect, it } from 'vitest';
import { loginPath, safeReturnPath } from './return-path.ts';

const FALLBACK = '/fr/account';

describe('retour après connexion : chemin interne uniquement (FS CPT-02, SEC-13)', () => {
	it.each([
		'/fr/manage/venues',
		'/fr/manage/_kit?q=salle&page=2#liste',
		'/en',
		'/fr/account?tab=a%20b'
	])('accepte %s', (path) => {
		expect(safeReturnPath(path, FALLBACK)).toBe(path);
	});

	it.each([
		['//evil.example', 'double barre'],
		['/\\evil.example', 'barre oblique inverse'],
		['\\\\evil.example', 'deux barres inverses'],
		['https://evil.example/fr', 'URL absolue'],
		['HTTPS://evil.example', 'schéma en majuscules'],
		['javascript:alert(1)', 'schéma javascript'],
		['data:text/html,x', 'schéma data'],
		['//evil.example/%2e%2e', 'double barre encodée dans le chemin'],
		['/%2Fevil.example', 'barre encodée'],
		['/%5Cevil.example', 'barre inverse encodée'],
		['/%252Fevil.example', 'double encodage'],
		['/%25252Fevil.example', 'triple encodage'],
		['/fr\nSet-Cookie: x', 'saut de ligne'],
		['/fr%0d%0aevil', 'saut de ligne encodé'],
		['/\tevil.example', 'tabulation'],
		[' /fr', 'espace initial'],
		['fr/account', 'chemin relatif'],
		['/%E0%A4%A', 'encodage invalide'],
		['', 'vide']
	])('refuse %s (%s)', (path) => {
		expect(safeReturnPath(path, FALLBACK)).toBe(FALLBACK);
	});

	it('refuse une valeur absente', () => {
		expect(safeReturnPath(null, FALLBACK)).toBe(FALLBACK);
		expect(safeReturnPath(undefined, FALLBACK)).toBe(FALLBACK);
	});

	it('construit le lien de connexion avec retour', () => {
		expect(loginPath('fr')).toBe('/fr/account/login');
		expect(loginPath('en', '/en/manage?x=1')).toBe(
			'/en/account/login?returnTo=%2Fen%2Fmanage%3Fx%3D1'
		);
	});
});
