import { clearMocks, mockIPC } from '@tauri-apps/api/mocks';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cacheInstance } from '#lib/offline/policy.ts';
import { network, resetNetworkForTests } from '#lib/offline/network.svelte.ts';
import { describeError, NativeRefusalError, OfflineError } from './errors.ts';
import { http, setApiBaseUrl, setNativeInstance, type HttpResponse } from './http.ts';
import { createTauriTransport } from './tauri-transport.ts';
import { setTransport } from './transport.ts';

type Args = Record<string, unknown>;
type Call = { command: string; args: Args };

let calls: Call[];

function shell(answer: (call: Call) => unknown): void {
	mockIPC((command, args) => {
		const call = { command, args: (args ?? {}) as Args };
		calls.push(call);
		return answer(call);
	});
}

const reply = (status: number, value: unknown = null, headers: Record<string, string> = {}) => ({
	status,
	headers: { 'content-type': 'application/ld+json', ...headers },
	body: value === null ? { kind: 'empty' } : { kind: 'json', value },
	sessionEnded: false
});

const refuse = (code: string) => () => {
	// La coquille rejette avec un objet `{ code, message }`, pas une `Error`.
	throw { code, message: 'refused' };
};

beforeEach(() => {
	// `mockIPC` pose ses points d'entrée sur `window`, absent de Node.
	vi.stubGlobal('window', globalThis);
	calls = [];
	resetNetworkForTests();
	setTransport(createTauriTransport(() => 'instance-1'));
	setNativeInstance('https://asso.example:443');
});

afterEach(() => {
	clearMocks();
	vi.unstubAllGlobals();
	setTransport(undefined);
	setApiBaseUrl(undefined);
	resetNetworkForTests();
});

describe('transport de l’application (SEC-20 b)', () => {
	it('confie la requête à `api_request` : chemin, paramètres, en-têtes, délai, instance', async () => {
		shell(() => reply(200, { member: [] }));

		const response = await http<HttpResponse<unknown>>('/api/events?page=2&tag%5B%5D=a', {
			method: 'GET',
			timeoutMs: 60_000
		});

		expect(response.data).toEqual({ member: [] });
		expect(calls).toHaveLength(1);
		expect(calls[0]?.command).toBe('api_request');
		expect(calls[0]?.args).toMatchObject({
			method: 'GET',
			path: '/api/events',
			query: [
				['page', '2'],
				['tag[]', 'a']
			],
			headers: { accept: 'application/ld+json' },
			timeoutMs: 60_000,
			instanceId: 'instance-1'
		});
		expect(calls[0]?.args.body).toBeUndefined();
	});

	it('cloisonne le cache par l’origine annoncée par la coquille (FS MOB-03)', () => {
		expect(cacheInstance()).toBe('https://asso.example:443');
	});

	it('envoie un corps JSON, et un fichier en base64', async () => {
		shell(() => reply(201, { id: '1' }));

		await http('/api/venues', { method: 'POST', body: JSON.stringify({ name: 'Été' }) });
		const form = new FormData();
		form.append('purpose', 'poster');
		form.append('file', new File([new Uint8Array([0, 255, 1])], 'plan.png', { type: 'image/png' }));
		await http('/api/files', { method: 'POST', body: form });

		expect(calls[0]?.args.body).toEqual({ kind: 'json', value: { name: 'Été' } });
		expect(calls[1]?.args.body).toEqual({
			kind: 'multipart',
			parts: [
				{ name: 'purpose', value: 'poster' },
				{ name: 'file', dataBase64: 'AP8B', fileName: 'plan.png', contentType: 'image/png' }
			]
		});
	});

	it('encode un gros fichier sans dépasser la limite d’arguments', async () => {
		shell(() => reply(201, { id: '1' }));
		const form = new FormData();
		form.append('file', new File([new Uint8Array(200_000).fill(7)], 'a.bin'));
		await http('/api/files', { method: 'POST', body: form });

		const { parts } = calls[0]?.args.body as { parts: Array<{ dataBase64: string }> };
		expect(atob(parts[0]?.dataBase64 ?? '')).toHaveLength(200_000);
	});

	it('rend les fichiers binaires et les réponses sans corps', async () => {
		shell(({ args }) =>
			args.path === '/api/files/1'
				? {
						...reply(200, null, { 'content-type': 'image/png' }),
						body: { kind: 'binary', base64: 'AP8B' }
					}
				: reply(204)
		);

		const file = await http<HttpResponse<Blob>>('/api/files/1', { method: 'GET' });
		const deleted = await http<HttpResponse<unknown>>('/api/venues/1', { method: 'DELETE' });

		expect(new Uint8Array(await file.data.arrayBuffer())).toEqual(new Uint8Array([0, 255, 1]));
		expect(deleted.status).toBe(204);
	});

	it('passe la connexion et la déconnexion par leurs commandes, sans que le jeton apparaisse', async () => {
		shell(({ command }) =>
			command === 'login' ? { response: reply(200, { account: 1 }), storage: 'keyring' } : null
		);

		const login = await http<HttpResponse<unknown>>('/api/auth/login', {
			method: 'POST',
			body: JSON.stringify({ email: 'a@b.c', password: 'secret' })
		});
		await http('/api/auth/logout', { method: 'POST' });

		expect(login.data).toEqual({ account: 1 });
		expect(calls.map((call) => call.command)).toEqual(['login', 'logout']);
		// CLI-14 : la coquille refuse d'envoyer les identifiants à une autre instance que l'affichée.
		expect(calls.map((call) => call.args.instanceId)).toEqual(['instance-1', 'instance-1']);
		expect(calls[0]?.args).toMatchObject({
			credentials: { email: 'a@b.c', password: 'secret' }
		});
	});

	it.each(['network', 'timeout'])('« %s » : hors ligne', async (code) => {
		shell(refuse(code));

		await expect(http('/api/venues/unknown', { method: 'GET' })).rejects.toBeInstanceOf(
			OfflineError
		);
		expect(network.online).toBe(false);
	});

	it.each(['incompatible_instance', 'too_large', 'foreign_redirect', 'instance_changed'])(
		'« %s » : un refus expliqué, pas une coupure',
		async (code) => {
			shell(refuse(code));

			const error = await http('/api/venues', { method: 'POST', body: '{}' }).catch(
				(reason: unknown) => reason
			);

			expect(error).toBeInstanceOf(NativeRefusalError);
			expect(describeError(error).key).toBe(`mobile.errors.${code}`);
			expect(network.online).toBe(true);
		}
	);

	it('un abandon rend la main sans attendre la coquille', async () => {
		shell(() => new Promise(() => undefined));
		const controller = new AbortController();
		const pending = http('/api/venues', { method: 'GET', signal: controller.signal });
		controller.abort();

		await expect(pending).rejects.toMatchObject({ name: 'AbortError' });
		expect(network.online).toBe(true);
	});
});
