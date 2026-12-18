import { afterEach, describe, expect, it } from 'vitest';
import { ANONYMOUS, cacheKey, normalizeCacheUrl } from './cache.ts';
import {
	isNeverCached,
	isPublicRead,
	partitionFor,
	responseAllowsCache,
	setCacheAccount,
	setCacheInstance
} from './policy.ts';

afterEach(() => {
	setCacheAccount(null, false);
	setCacheInstance('local');
});

describe('clés du cache hors ligne (FS HL-01)', () => {
	it('trie les paramètres : deux écritures de la même URL sont la même entrée', () => {
		expect(normalizeCacheUrl('/api/x?b=2&a=1')).toBe('/api/x?a=1&b=2');
		expect(normalizeCacheUrl('/api/x?a=1&b=2')).toBe('/api/x?a=1&b=2');
		expect(normalizeCacheUrl('/api/x?tag=b&tag=a')).toBe('/api/x?tag=a&tag=b');
		expect(normalizeCacheUrl('/api/x')).toBe('/api/x');
	});

	it("ignore l'origine et le fragment, garde l'encodage", () => {
		expect(normalizeCacheUrl('https://asso.test/api/x?q=caf%C3%A9#haut')).toBe(
			'/api/x?q=caf%C3%A9'
		);
		expect(normalizeCacheUrl('/api/x?order%5Bname%5D=asc&page=2')).toBe(
			'/api/x?order%5Bname%5D=asc&page=2'
		);
	});

	it('la clé cloisonne par instance (origine exacte) et par compte', () => {
		const url = '/api/me/registrations';
		const keys = new Set([
			cacheKey({ instance: 'https://a.test', account: 'u1' }, url),
			cacheKey({ instance: 'https://a.test', account: 'u2' }, url),
			cacheKey({ instance: 'https://a.test:8443', account: 'u1' }, url),
			cacheKey({ instance: 'http://a.test', account: 'u1' }, url),
			cacheKey({ instance: 'https://a.test', account: ANONYMOUS }, url)
		]);
		expect(keys.size).toBe(5);
	});
});

describe("règles d'activation du cache (FS HL-07, HL-08, SEC-15)", () => {
	it('les lectures publiques vont toujours dans la partition anonyme', () => {
		setCacheInstance('https://asso.test');
		expect(isPublicRead('/api/public/events/salon/sessions?day=2027-03-27')).toBe(true);
		expect(isPublicRead('/api/instance')).toBe(true);
		expect(isPublicRead('/api/me')).toBe(false);

		expect(partitionFor('/api/instance')).toEqual({
			instance: 'https://asso.test',
			account: ANONYMOUS
		});
		setCacheAccount('u1', true);
		expect(partitionFor('/api/public/events')).toEqual({
			instance: 'https://asso.test',
			account: ANONYMOUS
		});
	});

	it("le cache des espaces connectés n'existe qu'après le choix « appareil personnel »", () => {
		setCacheInstance('https://asso.test');
		expect(partitionFor('/api/me/registrations')).toBeUndefined();

		setCacheAccount('u1', false);
		expect(partitionFor('/api/me/registrations')).toBeUndefined();

		setCacheAccount('u1', true);
		expect(partitionFor('/api/me/registrations')).toEqual({
			instance: 'https://asso.test',
			account: 'u1'
		});

		setCacheAccount(null, true);
		expect(partitionFor('/api/me/registrations')).toBeUndefined();
	});

	it('ne met jamais en cache authentification, utilisateurs, journaux, exports', () => {
		setCacheAccount('u1', true);
		for (const url of [
			'/api/auth/login',
			'/api/users?q=a',
			'/api/users/123',
			'/api/instance/users',
			'/api/instance/users/123',
			'/api/audit-logs',
			'/api/instance/audit-logs',
			'/api/events/1/audit-logs',
			'/api/venues/1/audit-logs',
			'/api/me/export',
			'/api/me/auth-sessions',
			'/api/events/1/registrations/export',
			'/api/events/1/exports/volunteers'
		]) {
			expect(isNeverCached(url), url).toBe(true);
			expect(partitionFor(url), url).toBeUndefined();
		}
		expect(isNeverCached('/api/events/1')).toBe(false);
		// Mes séances animées (FS HL-05 b), à ne pas confondre avec les sessions de connexion.
		expect(isNeverCached('/api/me/sessions')).toBe(false);
	});

	it('respecte X-Offline-Cache: deny dans le navigateur seulement', () => {
		const deny = new Headers({ 'X-Offline-Cache': 'deny' });
		expect(responseAllowsCache(deny, 'web')).toBe(false);
		expect(responseAllowsCache(new Headers({ 'x-offline-cache': ' DENY ' }), 'web')).toBe(false);
		expect(responseAllowsCache(deny, 'app')).toBe(true);
		expect(responseAllowsCache(new Headers(), 'web')).toBe(true);
	});
});
