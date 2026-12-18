import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { network, resetNetworkForTests } from '#lib/offline/network.svelte.ts';
import { NetworkError, OfflineError } from './errors.ts';
import { CLIENT_HEADER, http, setApiBaseUrl, type HttpResponse } from './http.ts';
import { setTransport, type Transport } from './transport.ts';

type Call = { url: string; init: RequestInit };

function fakeTransport(
	routes: Record<string, (init: RequestInit) => Response | Promise<Response>>,
	client: Transport['client'] = 'web'
): Call[] {
	const calls: Call[] = [];
	setTransport({
		client,
		async request(url, init) {
			calls.push({ url, init });
			const route = routes[url];
			return route ? route(init) : new Response('', { status: 404 });
		}
	});
	return calls;
}

const json = (body: unknown, type = 'application/ld+json') =>
	new Response(JSON.stringify(body), { status: 200, headers: { 'content-type': type } });

beforeEach(() => {
	resetNetworkForTests();
});

afterEach(() => {
	setTransport(undefined);
	setApiBaseUrl(undefined);
	resetNetworkForTests();
	vi.useRealTimers();
});

describe('http (couche réseau unique)', () => {
	it("envoie l'en-tête client obligatoire et demande du JSON-LD", async () => {
		setApiBaseUrl('');
		const calls = fakeTransport({ '/api/instance': () => json({ name: 'Test' }) });

		const response = await http<HttpResponse<{ name: string }>>('/api/instance', { method: 'GET' });

		expect(response.status).toBe(200);
		expect(response.data).toEqual({ name: 'Test' });
		const headers = new Headers(calls[0]?.init.headers);
		expect(headers.get(CLIENT_HEADER)).toBe('web');
		expect(headers.get('Accept')).toBe('application/ld+json');
	});

	it("annonce « app » quand le transport est celui de l'application", async () => {
		setApiBaseUrl('');
		const calls = fakeTransport({ '/api/instance': () => json({}) }, 'app');

		await http('/api/instance');

		expect(new Headers(calls[0]?.init.headers).get(CLIENT_HEADER)).toBe('app');
	});

	it('déclare un type JSON sur toute écriture, même sans corps, sauf en multipart (SEC-13)', async () => {
		setApiBaseUrl('');
		const calls = fakeTransport({ '/api/x': () => json({}) });

		await http('/api/x', { method: 'DELETE' });
		await http('/api/x', { method: 'POST', body: new FormData() });
		await http('/api/x');

		const types = calls.map((call) => new Headers(call.init.headers).get('Content-Type'));
		expect(types).toEqual(['application/json', null, null]);
	});

	it("lit l'URL de base de l'instance dans /instance.json, une seule fois", async () => {
		const calls = fakeTransport({
			'/instance.json': () => json({ apiBaseUrl: 'https://api.asso.test/' }, 'application/json'),
			'https://api.asso.test/api/instance': () => json({ name: 'Séparée' })
		});

		await http('/api/instance');
		const second = await http<HttpResponse<{ name: string }>>('/api/instance');

		expect(second.data.name).toBe('Séparée');
		expect(calls.map((call) => call.url)).toEqual([
			'/instance.json',
			'https://api.asso.test/api/instance',
			'https://api.asso.test/api/instance'
		]);
	});

	it('retombe sur la même origine si /instance.json est absent ou illisible', async () => {
		const calls = fakeTransport({ '/api/instance': () => json({ name: 'Locale' }) });

		const response = await http<HttpResponse<{ name: string }>>('/api/instance');

		expect(response.data.name).toBe('Locale');
		expect(calls.at(-1)?.url).toBe('/api/instance');
	});

	it("ne lève pas sur un statut d'erreur, rend le corps problem+json et reste en ligne", async () => {
		setApiBaseUrl('');
		fakeTransport({
			'/api/missing': () =>
				new Response(JSON.stringify({ status: 500, detail: 'Boom' }), {
					status: 500,
					headers: { 'content-type': 'application/problem+json' }
				})
		});

		const response = await http<HttpResponse<{ detail: string }>>('/api/missing');

		expect(response.status).toBe(500);
		expect(response.data.detail).toBe('Boom');
		// Une réponse 5xx n'est pas un état hors ligne (FS §4.13).
		expect(network.online).toBe(true);
	});

	it('rend un Blob pour une réponse binaire et rien pour un 204', async () => {
		setApiBaseUrl('');
		fakeTransport({
			'/api/file': () =>
				new Response(new Uint8Array([37, 80, 68, 70]), {
					status: 200,
					headers: { 'content-type': 'application/pdf' }
				}),
			'/api/empty': () => new Response(null, { status: 204 })
		});

		const file = await http<HttpResponse<Blob>>('/api/file');
		const empty = await http<HttpResponse<undefined>>('/api/empty', { method: 'DELETE' });

		expect(file.data).toBeInstanceOf(Blob);
		expect(file.data.size).toBe(4);
		expect(empty.data).toBeUndefined();
	});
});

describe('http hors ligne (FS HL-02, HL-04)', () => {
	it('refuse toute écriture hors ligne SANS appeler le transport (aucune requête ne part)', async () => {
		setApiBaseUrl('');
		const calls = fakeTransport({});
		resetNetworkForTests(false);

		for (const method of ['POST', 'PUT', 'DELETE', 'PATCH']) {
			const attempt = http('/api/things', { method, body: '{}' });
			await expect(attempt).rejects.toBeInstanceOf(OfflineError);
			await expect(attempt).rejects.toMatchObject({ reason: 'write' });
		}

		expect(calls).toEqual([]);
	});

	it('une lecture sans réponse passe hors ligne et, sans cache, lève « non disponible »', async () => {
		setApiBaseUrl('');
		fakeTransport({
			'/api/instance': () => {
				throw new TypeError('Failed to fetch');
			}
		});

		await expect(http('/api/instance')).rejects.toMatchObject({ reason: 'not-cached' });
		expect(network.online).toBe(false);
	});

	it('hors ligne, une lecture ne touche pas le réseau', async () => {
		setApiBaseUrl('');
		const calls = fakeTransport({ '/api/instance': () => json({}) });
		resetNetworkForTests(false);

		await expect(http('/api/instance')).rejects.toBeInstanceOf(OfflineError);
		expect(calls).toEqual([]);
	});

	it('une écriture émise restée sans réponse lève NetworkError et passe hors ligne', async () => {
		setApiBaseUrl('');
		fakeTransport({
			'/api/things': () => {
				throw new TypeError('Failed to fetch');
			}
		});

		await expect(http('/api/things', { method: 'POST' })).rejects.toBeInstanceOf(NetworkError);
		expect(network.online).toBe(false);
	});

	it('un délai sans réponse vaut hors ligne (8 s par défaut, réglable)', async () => {
		setApiBaseUrl('');
		fakeTransport({
			'/api/slow': (init) =>
				new Promise<Response>((_resolve, reject) => {
					init.signal?.addEventListener('abort', () => reject(init.signal?.reason));
				})
		});

		await expect(http('/api/slow', { timeoutMs: 20 })).rejects.toBeInstanceOf(OfflineError);
		expect(network.online).toBe(false);
	});

	it("l'abandon par l'appelant n'est pas un état hors ligne", async () => {
		setApiBaseUrl('');
		fakeTransport({
			'/api/slow': (init) =>
				new Promise<Response>((_resolve, reject) => {
					init.signal?.addEventListener('abort', () =>
						reject(new DOMException('Abandon', 'AbortError'))
					);
				})
		});
		const controller = new AbortController();

		const pending = http('/api/slow', { signal: controller.signal });
		controller.abort();

		await expect(pending).rejects.toMatchObject({ name: 'AbortError' });
		expect(network.online).toBe(true);
	});

	it('la sonde (offlineCache: skip) émet la requête même hors ligne et rétablit l’état', async () => {
		setApiBaseUrl('');
		const calls = fakeTransport({ '/api/instance': () => json({}) });
		resetNetworkForTests(false);

		await http('/api/instance', { offlineCache: 'skip' });

		expect(calls).toHaveLength(1);
		expect(network.online).toBe(true);
	});
});
