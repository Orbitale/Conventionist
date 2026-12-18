/**
 * Transport de l'application (ARCHITECTURE §4.3, §4.5, SEC-20 b) : toute requête passe par la
 * commande native `api_request`, qui résout l'instance active, ajoute le jeton — que le JavaScript
 * ne voit jamais — et refuse toute autre origine.
 *
 * Même contrat que `browserTransport` : rend une `Response` pour tout statut HTTP, rejette s'il n'y
 * a pas de réponse. Un refus de la coquille (instance incompatible, réponse trop volumineuse…) lève
 * `NativeRefusalError`, que la couche réseau ne confond pas avec une coupure.
 */
import { invoke } from '@tauri-apps/api/core';
import { base64ToBytes, blobToBase64 } from './base64.ts';
import { NativeRefusalError } from './errors.ts';
import type { Transport } from './transport.ts';

type NativeBody =
	{ kind: 'json'; value: unknown } | { kind: 'multipart'; parts: Array<Record<string, string>> };

type NativeResponse = {
	status: number;
	headers: Record<string, string>;
	body: { kind: 'empty' } | { kind: 'json'; value: unknown } | { kind: 'binary'; base64: string };
	sessionEnded: boolean;
};

/** Absence de réponse HTTP : seuls ces codes font passer l'application hors ligne (FS §4.13). */
const NO_ANSWER = new Set(['network', 'timeout']);
/** En-têtes que la coquille pose elle-même. */
const NATIVE_HEADERS = new Set(['x-conventionist-client', 'content-type']);
const LOGIN_PATH = '/api/auth/login';
const LOGOUT_PATH = '/api/auth/logout';

async function nativeBody(body: BodyInit | null | undefined): Promise<NativeBody | undefined> {
	if (body === null || body === undefined || body === '') return undefined;
	if (typeof body === 'string') return { kind: 'json', value: JSON.parse(body) };
	if (body instanceof FormData) {
		const parts: Array<Record<string, string>> = [];
		for (const [name, value] of body.entries()) {
			parts.push(
				typeof value === 'string'
					? { name, value }
					: {
							name,
							dataBase64: await blobToBase64(value),
							fileName: value.name,
							contentType: value.type || 'application/octet-stream'
						}
			);
		}
		return { kind: 'multipart', parts };
	}
	throw new TypeError('Corps de requête non pris en charge par l’application');
}

function toResponse({ status, headers, body }: NativeResponse): Response {
	// Un `Response` de statut 204, 205 ou 304 n'admet pas de corps.
	const content =
		body.kind === 'empty' || [204, 205, 304].includes(status)
			? null
			: body.kind === 'json'
				? JSON.stringify(body.value)
				: base64ToBytes(body.base64);
	return new Response(content, { status, headers });
}

/** Rejette dès l'abandon ; la commande native, elle, se termine de son côté et son résultat est ignoré. */
function abortable<T>(work: Promise<T>, signal: AbortSignal | null | undefined): Promise<T> {
	if (!signal) return work;
	return new Promise((resolve, reject) => {
		const abort = () => reject(signal.reason ?? new DOMException('Abandon', 'AbortError'));
		if (signal.aborted) {
			abort();
			return;
		}
		signal.addEventListener('abort', abort, { once: true });
		work.then(resolve, reject).finally(() => signal.removeEventListener('abort', abort));
	});
}

async function send(command: string, args: Record<string, unknown>): Promise<unknown> {
	try {
		return await invoke(command, args);
	} catch (error) {
		const raw = (error as { code?: unknown } | null | undefined)?.code;
		const code = typeof raw === 'string' ? raw : 'internal';
		if (NO_ANSWER.has(code)) throw new TypeError(`Aucune réponse (${code})`, { cause: error });
		throw new NativeRefusalError(code, { cause: error });
	}
}

/** `instanceId` : l'instance affichée ; la coquille refuse la requête si l'active n'est plus elle. */
export function createTauriTransport(instanceId: () => string | null): Transport {
	return {
		client: 'app',
		request(url, init, options) {
			const run = async (): Promise<Response> => {
				const { pathname, searchParams } = new URL(url, 'http://app.invalid');
				const method = (init.method ?? 'GET').toUpperCase();
				const body = await nativeBody(init.body);

				// Ces deux opérations délivrent ou révoquent le jeton : commandes dédiées, dont la
				// réponse ne le contient pas.
				if (method === 'POST' && pathname === LOGIN_PATH && body?.kind === 'json') {
					const { response } = (await send('login', {
						credentials: body.value,
						instanceId: instanceId() ?? undefined
					})) as {
						response: NativeResponse;
					};
					return toResponse(response);
				}
				if (method === 'POST' && pathname === LOGOUT_PATH) {
					await send('logout', { instanceId: instanceId() ?? undefined });
					return new Response(null, { status: 204 });
				}

				const headers: Record<string, string> = {};
				new Headers(init.headers).forEach((value, name) => {
					if (!NATIVE_HEADERS.has(name)) headers[name] = value;
				});
				const response = await send('api_request', {
					method,
					path: pathname,
					query: [...searchParams.entries()],
					body,
					headers,
					timeoutMs: options?.timeoutMs,
					instanceId: instanceId() ?? undefined
				});
				return toResponse(response as NativeResponse);
			};
			return abortable(run(), init.signal);
		}
	};
}
