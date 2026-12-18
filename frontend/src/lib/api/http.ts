/**
 * Point de passage UNIQUE des requêtes vers l'API (docs/ARCHITECTURE.md §4.3, §4.4) : « mutator »
 * du client généré par orval (`src/lib/api/generated/`).
 *
 * Il gère : l'URL de base de l'instance (lue à l'exécution), les en-têtes obligatoires, le délai
 * de 8 s, l'état réseau, le cache hors ligne (réseau d'abord, repli sur cache), le refus des
 * écritures hors ligne SANS appeler le transport, et les réponses binaires en `Blob`.
 *
 * Il ne lève pas sur un statut d'erreur (le client généré type `{ data, status, headers }`) :
 * utiliser `api()` de `errors.ts` pour obtenir « la donnée ou une erreur typée ». Il lève
 * `OfflineError` (écriture hors ligne, lecture absente du cache) et `NetworkError` (écriture
 * émise restée sans réponse).
 */
import { deleteEntry, readEntry, writeEntry, type CachePartition } from '#lib/offline/cache.ts';
import {
	OFFLINE_TIMEOUT_MS,
	isOnline,
	reportNetworkFailure,
	reportNetworkSuccess
} from '#lib/offline/network.svelte.ts';
import {
	isPublicRead,
	partitionFor,
	responseAllowsCache,
	setCacheInstance
} from '#lib/offline/policy.ts';
import { recordCacheHit } from '#lib/offline/usage.svelte.ts';
import { NativeRefusalError, NetworkError, OfflineError } from './errors.ts';
import { captureIdentity, ensureIdentity } from './identity.ts';
import { getTransport } from './transport.ts';

/** Forme des réponses attendue par le client généré. */
export type HttpResponse<TData = unknown> = {
	data: TData;
	status: number;
	headers: Headers;
};

export type HttpOptions = RequestInit & {
	/**
	 * `default` : cache selon les règles de `offline/policy.ts`.
	 * `skip` : ni lecture ni écriture du cache (sonde réseau, réponses obtenues par lien signé,
	 * lectures d'authentification).
	 */
	offlineCache?: 'default' | 'skip';
	/** `skip` : lecture qui sert justement à savoir quel compte est connecté (`GET /api/me`). */
	identityCheck?: 'default' | 'skip';
	/** Délai sans réponse avant de considérer l'appareil hors ligne (8 s ; plus pour un export long). */
	timeoutMs?: number;
};

export const CLIENT_HEADER = 'X-Conventionist-Client';
/** En-tête AJOUTÉ par cette couche à une réponse servie depuis le cache : date ISO de l'entrée. */
export const FROM_CACHE_HEADER = 'X-Conventionist-Cached-At';

let apiBaseUrl: Promise<string> | undefined;

function normalizeBaseUrl(baseUrl: string): string {
	return baseUrl.replace(/\/+$/, '');
}

function rememberInstance(baseUrl: string): string {
	if (baseUrl !== '') {
		try {
			setCacheInstance(new URL(baseUrl).origin);
		} catch {
			// URL de base relative : même origine que le site.
		}
	} else if (typeof location !== 'undefined') {
		setCacheInstance(location.origin);
	}
	return baseUrl;
}

/**
 * Application : c'est la coquille native qui connaît l'adresse de l'instance active ; les chemins
 * restent relatifs, et le cache est cloisonné par l'origine exacte qu'elle annonce (FS MOB-03).
 */
export function setNativeInstance(origin: string): void {
	setCacheInstance(origin);
	apiBaseUrl = Promise.resolve('');
}

/** Fixe l'URL de base de l'instance (tests, variante à deux origines). */
export function setApiBaseUrl(baseUrl: string | undefined): void {
	apiBaseUrl =
		baseUrl === undefined
			? undefined
			: Promise.resolve(rememberInstance(normalizeBaseUrl(baseUrl)));
}

/**
 * URL de base de l'API, lue une fois dans `/instance.json` : jamais figée à la construction
 * (ARCHITECTURE §3.6). Vide = même origine que le site (déploiement par défaut).
 */
export function resolveApiBaseUrl(): Promise<string> {
	apiBaseUrl ??= getTransport()
		.request('/instance.json', { headers: { Accept: 'application/json' } })
		.then(async (response) => {
			if (!response.ok) return '';
			const config: unknown = await response.json();
			const baseUrl =
				typeof config === 'object' &&
				config !== null &&
				'apiBaseUrl' in config &&
				typeof config.apiBaseUrl === 'string'
					? normalizeBaseUrl(config.apiBaseUrl)
					: '';
			storeBaseUrl(baseUrl);
			return baseUrl;
		})
		// Fichier illisible (hors ligne sans service worker) : dernière valeur connue, sinon même origine.
		.catch(() => storedBaseUrl())
		.then(rememberInstance);

	return apiBaseUrl;
}

const BASE_URL_KEY = 'conventionist:api-base-url';

function storeBaseUrl(baseUrl: string): void {
	try {
		globalThis.localStorage?.setItem(BASE_URL_KEY, baseUrl);
	} catch {
		// Stockage indisponible : la valeur sera relue au prochain démarrage.
	}
}

function storedBaseUrl(): string {
	try {
		return globalThis.localStorage?.getItem(BASE_URL_KEY) ?? '';
	} catch {
		return '';
	}
}

async function readBody(response: Response): Promise<{ data: unknown; text?: string }> {
	if (response.status === 204 || response.status === 205) return { data: undefined };

	const contentType = response.headers.get('content-type') ?? '';
	if (contentType.includes('json')) {
		const text = await response.text();
		return { data: text === '' ? undefined : JSON.parse(text), text };
	}

	return { data: await response.blob() };
}

function isCallerAbort(error: unknown, signal: AbortSignal | null | undefined): boolean {
	return (
		signal?.aborted === true &&
		error instanceof DOMException &&
		(error.name === 'AbortError' || error.name === 'TimeoutError')
	);
}

/** Envoie la requête ; rejette si aucune réponse HTTP n'arrive dans le délai. */
async function send(url: string, options: HttpOptions, headers: Headers): Promise<Response> {
	const {
		offlineCache: _offlineCache,
		identityCheck: _identityCheck,
		timeoutMs = OFFLINE_TIMEOUT_MS,
		...init
	} = options;
	void _offlineCache;
	void _identityCheck;
	const controller = new AbortController();
	const abortFromCaller = () => controller.abort(init.signal?.reason);
	// Déjà abandonnée par l'appelant : rien ne part.
	if (init.signal?.aborted) {
		throw init.signal.reason ?? new DOMException('Abandon', 'AbortError');
	}
	init.signal?.addEventListener('abort', abortFromCaller, { once: true });
	const timer = setTimeout(
		() => controller.abort(new DOMException('Délai dépassé', 'TimeoutError')),
		timeoutMs
	);

	try {
		return await getTransport().request(
			url,
			{ ...init, headers, signal: controller.signal },
			{ timeoutMs }
		);
	} finally {
		clearTimeout(timer);
		init.signal?.removeEventListener('abort', abortFromCaller);
	}
}

/** Partition d'une lecture, figée à son départ : elle ne suit pas un changement de compte. */
function partitionOf(path: string, options: HttpOptions): CachePartition | undefined {
	return options.offlineCache === 'skip' ? undefined : partitionFor(path);
}

async function fromCache<T>(
	path: string,
	partition: CachePartition | undefined
): Promise<T | undefined> {
	if (!partition) return undefined;
	const cached = await readEntry(partition, path);
	if (!cached) return undefined;

	recordCacheHit(cached.storedAt);
	return {
		data: typeof cached.body === 'string' ? JSON.parse(cached.body) : cached.body,
		status: 200,
		headers: new Headers({
			'content-type': cached.contentType,
			[FROM_CACHE_HEADER]: new Date(cached.storedAt).toISOString()
		})
	} as T;
}

async function updateCache(
	path: string,
	partition: CachePartition | undefined,
	stillValid: () => boolean,
	response: Response,
	body: { data: unknown; text?: string }
): Promise<void> {
	if (!partition || !stillValid()) return;

	if ([401, 403, 404, 410].includes(response.status)) {
		await deleteEntry(partition, path);
		return;
	}
	// Seules les réponses 200 sont mises en cache ; jamais une erreur (SEC-15).
	if (response.status !== 200) return;
	if (!responseAllowsCache(response.headers, getTransport().client)) {
		await deleteEntry(partition, path);
		return;
	}

	const contentType = response.headers.get('content-type') ?? 'application/octet-stream';
	if (body.text !== undefined) {
		await writeEntry(partition, path, { contentType, body: body.text }, Date.now(), stillValid);
	} else if (body.data instanceof Blob) {
		await writeEntry(partition, path, { contentType, body: body.data }, Date.now(), stillValid);
	}
}

type UnauthorizedListener = (path: string) => void;
let onUnauthorized: UnauthorizedListener | undefined;

/** La session s'abonne aux 401 : révocation ou expiration → purge de la partition du compte. */
export function setUnauthorizedListener(listener: UnauthorizedListener | undefined): void {
	onUnauthorized = listener;
}

/** `.` et `..`, même encodés : `encodeURIComponent` les laisse, et l'URL les résoudrait. */
const DOT_SEGMENT = /(?:^|[/\\])(?:\.|%2e){1,2}(?:[/\\]|$)/i;

/** Refuse un chemin qui désignerait une autre opération que celle du client généré (SEC-20 b). */
function assertPlainPath(url: string): void {
	if (DOT_SEGMENT.test(url.split(/[?#]/, 1)[0] ?? '')) {
		throw new TypeError("Chemin d'API invalide");
	}
}

/**
 * Exécute une requête d'API. `url` est le chemin produit par le client généré (`/api/…`).
 */
export async function http<T>(url: string, options: HttpOptions = {}): Promise<T> {
	const method = (options.method ?? 'GET').toUpperCase();
	const isRead = method === 'GET' || method === 'HEAD';
	assertPlainPath(url);
	const isPublic = isRead && isPublicRead(url);

	// FS HL-04 : aucune écriture ne quitte l'appareil hors ligne ; le transport n'est pas appelé.
	if (!isRead && !isOnline()) throw new OfflineError('write');

	// La requête part avec le cookie du navigateur : il doit être celui du compte que montre la page.
	const ofAccount = !isPublic && options.identityCheck !== 'skip' && !url.startsWith('/api/auth/');
	if (ofAccount && isOnline()) {
		try {
			await ensureIdentity();
		} catch (error) {
			// Réseau perdu pendant la vérification : une lecture se rabat sur le cache, ci-dessous.
			if (!(error instanceof OfflineError)) throw error;
			if (!isRead) throw new OfflineError('write');
		}
	}

	// Hors ligne : la lecture vient du cache, sans attendre un délai réseau à chaque requête. Le
	// retour en ligne est détecté par l'évènement `online` ou par la sonde (offline/network).
	if (isRead && !isOnline() && options.offlineCache !== 'skip') {
		const cached =
			method === 'GET' ? await fromCache<T>(url, partitionOf(url, options)) : undefined;
		if (cached) return cached;
		throw new OfflineError('not-cached');
	}

	const baseUrl = await resolveApiBaseUrl();
	const headers = new Headers(options.headers);
	if (!headers.has('Accept')) headers.set('Accept', 'application/ld+json');
	headers.set(CLIENT_HEADER, getTransport().client);
	// SEC-13 : l'API exige ce type sur toute écriture du site, même sans corps (DELETE, POST vide).
	// Un corps multipart garde le type que le navigateur calcule avec sa frontière.
	if (!isRead && !headers.has('Content-Type') && !(options.body instanceof FormData)) {
		headers.set('Content-Type', 'application/json');
	}

	const partition = method === 'GET' ? partitionOf(url, options) : undefined;
	const sameIdentity = captureIdentity();
	const stillValid = isPublic ? () => true : sameIdentity;

	let response: Response;
	try {
		response = await send(baseUrl + url, options, headers);
	} catch (error) {
		if (isCallerAbort(error, options.signal)) throw error;
		// Application : refus de la coquille native, pas une coupure.
		if (error instanceof NativeRefusalError) throw error;

		// Aucune réponse HTTP (erreur réseau ou délai) : hors ligne, par définition (FS §4.13).
		reportNetworkFailure();
		if (!isRead) throw new NetworkError('Aucune réponse du serveur', { cause: error });
		const cached = stillValid() ? await fromCache<T>(url, partition) : undefined;
		if (cached) return cached;
		throw new OfflineError('not-cached');
	}

	// Toute réponse HTTP, même 4xx ou 5xx, prouve que le réseau répond.
	reportNetworkSuccess();

	const body = await readBody(response);
	if (method === 'GET') await updateCache(url, partition, stillValid, response, body);
	// Une réponse demandée par le compte précédent ne dit rien de la session du suivant.
	if (response.status === 401 && sameIdentity()) onUnauthorized?.(url);

	return { data: body.data, status: response.status, headers: response.headers } as T;
}

/** Vrai si la réponse a été servie depuis le cache hors ligne ; rend alors la date de l'entrée. */
export function cachedAt(response: { headers?: Headers }): Date | undefined {
	const raw = response.headers?.get(FROM_CACHE_HEADER);
	return raw ? new Date(raw) : undefined;
}
