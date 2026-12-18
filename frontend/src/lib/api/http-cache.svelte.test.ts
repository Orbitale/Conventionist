import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { ANONYMOUS, clearCache, listEntries } from '#lib/offline/cache.ts';
import { network, resetNetworkForTests } from '#lib/offline/network.svelte.ts';
import { setCacheAccount } from '#lib/offline/policy.ts';
import { cacheUsage, resetCacheUsage } from '#lib/offline/usage.svelte.ts';
import { MOCK_ACCOUNTS } from '#lib/session/mock-accounts.ts';
import { OfflineError } from './errors.ts';
import { cachedAt, http, setApiBaseUrl, type HttpResponse } from './http.ts';
import { mswTransport, simulationHandlers, type MswTransport } from './msw.ts';
import { createApiSimulation, type ApiSimulation, type KitItem } from './simulation.ts';
import { setTransport } from './transport.ts';

type Items = { member: KitItem[]; totalItems: number };

let simulation: ApiSimulation;
let transport: MswTransport;

const ACCOUNT = MOCK_ACCOUNTS.eventManager.id;
const items = (query = '') => http<HttpResponse<Items>>(`/api/_kit/items${query}`);
const accountEntries = async () => (await listEntries()).filter((e) => e.account !== ANONYMOUS);

beforeEach(async () => {
	await clearCache();
	resetNetworkForTests();
	resetCacheUsage();
	setApiBaseUrl('');
	simulation = createApiSimulation({ role: 'eventManager' });
	transport = mswTransport(simulationHandlers(simulation));
	setTransport(transport);
	setCacheAccount(ACCOUNT, true);
});

afterEach(() => {
	setTransport(undefined);
	setApiBaseUrl(undefined);
	setCacheAccount(null, false);
	resetNetworkForTests();
});

describe('réseau d’abord, repli sur le cache (FS HL-01, HL-02)', () => {
	it('en ligne, chaque lecture émet une requête et met le cache à jour', async () => {
		await items('?page=1');
		await items('?page=1');

		expect(transport.calls.filter((call) => call.url.includes('/api/_kit/items'))).toHaveLength(2);
		const entries = await accountEntries();
		expect(entries).toHaveLength(1);
		expect(entries[0]).toMatchObject({ account: ACCOUNT, url: '/api/_kit/items?page=1' });
	});

	it('hors ligne, la lecture en cache est rendue à l’identique et datée', async () => {
		const online = await items('?page=1');
		expect(cachedAt(online)).toBeUndefined();

		transport.offline = true;
		const offline = await items('?page=1');

		expect(network.online).toBe(false);
		expect(offline.status).toBe(200);
		expect(offline.data).toEqual(online.data);
		expect(cachedAt(offline)).toBeInstanceOf(Date);
		expect(cacheUsage.oldest).toBe(cachedAt(offline)?.getTime());
	});

	it('hors ligne, une lecture jamais faite lève « non disponible hors ligne »', async () => {
		await items('?page=1');
		transport.offline = true;
		await items('?page=1');

		const attempt = items('?page=2');
		await expect(attempt).rejects.toBeInstanceOf(OfflineError);
		await expect(attempt).rejects.toMatchObject({ reason: 'not-cached' });
	});

	it('les paramètres triés désignent la même entrée', async () => {
		await items('?page=1&itemsPerPage=30');
		transport.offline = true;

		const offline = await items('?itemsPerPage=30&page=1');

		expect(offline.data.member).toHaveLength(30);
	});

	it('aucune écriture ne passe par le transport hors ligne (HL-04)', async () => {
		await items();
		transport.offline = true;
		await items();
		const before = transport.calls.length;

		await expect(
			http('/api/_kit/items', { method: 'POST', body: JSON.stringify({ name: 'x' }) })
		).rejects.toMatchObject({ reason: 'write' });

		expect(transport.calls).toHaveLength(before);
		expect(simulation.requests.filter((request) => request.method !== 'GET')).toEqual([]);
	});
});

describe('confidentialité du cache (FS HL-07, HL-08 ; SEC-15)', () => {
	it('sans « appareil personnel », rien des espaces connectés n’est mis en cache', async () => {
		setCacheAccount(ACCOUNT, false);

		await items();
		transport.offline = true;

		await expect(items()).rejects.toBeInstanceOf(OfflineError);
		expect(await accountEntries()).toEqual([]);
	});

	it('une réponse marquée X-Offline-Cache: deny n’est jamais écrite dans un navigateur', async () => {
		const response = await http<HttpResponse<Items>>('/api/_kit/contacts');

		expect(response.status).toBe(200);
		expect(await accountEntries()).toEqual([]);
	});

	it('… mais elle l’est dans l’application mobile', async () => {
		setTransport(mswTransport(simulationHandlers(simulation), 'app'));

		await http('/api/_kit/contacts');

		expect((await accountEntries()).map((entry) => entry.url)).toEqual(['/api/_kit/contacts']);
	});

	it('une réponse 404 supprime l’entrée de la même URL', async () => {
		const [first] = simulation.items;
		await http(`/api/_kit/items/${first?.id}`);
		expect(await accountEntries()).toHaveLength(1);

		simulation.items.splice(0, 1);
		const gone = await http<HttpResponse>(`/api/_kit/items/${first?.id}`);

		expect(gone.status).toBe(404);
		expect(await accountEntries()).toEqual([]);
	});

	it('une réponse 401 supprime l’entrée et n’est pas mise en cache', async () => {
		await items();
		simulation.revokeSession();

		const refused = await items();

		expect(refused.status).toBe(401);
		expect(await accountEntries()).toEqual([]);
	});

	it('les réponses d’erreur et d’authentification ne sont jamais mises en cache', async () => {
		await http('/api/_kit/inconnu');
		await http('/api/me', { offlineCache: 'skip' });
		await http('/api/auth/login', { method: 'POST', body: '{}' });

		expect(await listEntries()).toEqual([]);
	});

	it('le cache ne contient ni en-tête ni jeton : seulement URL, type et corps', async () => {
		await http('/api/_kit/items?page=1', { headers: { Authorization: 'Bearer secret-123' } });

		const database = await new Promise<IDBDatabase>((resolve, reject) => {
			const request = indexedDB.open('conventionist-offline');
			request.onsuccess = () => resolve(request.result);
			request.onerror = () => reject(request.error);
		});
		const raw = await new Promise<unknown[]>((resolve, reject) => {
			const request = database.transaction('entries').objectStore('entries').getAll();
			request.onsuccess = () => resolve(request.result);
			request.onerror = () => reject(request.error);
		});
		database.close();

		expect(JSON.stringify(raw)).not.toContain('secret-123');
		expect(Object.keys(raw[0] as object).sort()).toEqual([
			'account',
			'body',
			'contentType',
			'instance',
			'key',
			'kind',
			'size',
			'storedAt',
			'url'
		]);
	});

	it('met en cache une image en binaire et la rend hors ligne', async () => {
		const online = await http<HttpResponse<Blob>>('/api/_kit/image');
		expect(online.data).toBeInstanceOf(Blob);

		transport.offline = true;
		const offline = await http<HttpResponse<Blob>>('/api/_kit/image');

		expect(offline.data).toBeInstanceOf(Blob);
		expect(offline.data.type).toBe('image/png');
		expect(offline.data.size).toBe(online.data.size);
	});
});
