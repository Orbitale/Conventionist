/**
 * Règles d'activation et de cloisonnement du cache hors ligne (FS HL-07, HL-08, SEC-15).
 *
 * - Les lectures PUBLIQUES (`/api/instance`, `/api/instance/legal`, `/api/public/…`) vont toujours dans la partition
 *   `anonyme` de l'instance, connecté ou non : le cache public est toujours actif.
 * - Toute autre lecture va dans la partition du COMPTE courant, et seulement si le cache des
 *   espaces connectés est actif : choix « appareil personnel » dans le navigateur, toujours dans
 *   l'application mobile. Sinon elle n'est ni écrite ni lue.
 * - Certaines lectures ne sont jamais mises en cache, quel que soit l'en-tête de la réponse
 *   (ceinture en plus de `X-Offline-Cache: deny`, posé par l'API).
 */
import { ANONYMOUS, type CachePartition } from './cache.ts';

export const OFFLINE_CACHE_HEADER = 'X-Offline-Cache';

/** Préfixes de lectures publiques (une audience = une opération, ARCHITECTURE §3.2). */
const PUBLIC_PREFIXES = ['/api/public/'];
const PUBLIC_PATHS = new Set(['/api/instance', '/api/instance/legal']);

/** Jamais en cache : authentification, listes d'utilisateurs, journaux, exports, liens signés. */
const NEVER_CACHED = [
	/^\/api\/auth(\/|$)/,
	/^\/api\/(instance\/)?users(\/|$)/,
	/\/audit-logs?(\/|$)/,
	/^\/api\/me\/(export|data|auth-sessions)(\/|$)/,
	/^\/api\/links?(\/|$)/,
	/\/exports?(\/|$)/
];

type CacheContext = {
	instance: string;
	account: string | null;
	accountCacheEnabled: boolean;
};

const context: CacheContext = {
	instance: typeof location === 'undefined' ? 'local' : location.origin,
	account: null,
	accountCacheEnabled: false
};

/** Origine exacte de l'instance active (changement d'instance dans l'application : MOB-03). */
export function setCacheInstance(origin: string): void {
	context.instance = origin;
}

let generation = 0;

/** Appelé par la session : compte courant et activation du cache des espaces connectés. */
export function setCacheAccount(account: string | null, accountCacheEnabled: boolean): void {
	if (account !== context.account) generation += 1;
	context.account = account;
	context.accountCacheEnabled = account !== null && accountCacheEnabled;
}

/** Change à chaque changement de compte : une réponse demandée avant n'entre plus dans le cache. */
export function cacheGeneration(): number {
	return generation;
}

export function cacheInstance(): string {
	return context.instance;
}

function pathOf(url: string): string {
	return new URL(url, 'http://cache.invalid').pathname;
}

export function isPublicRead(url: string): boolean {
	const path = pathOf(url);
	return PUBLIC_PATHS.has(path) || PUBLIC_PREFIXES.some((prefix) => path.startsWith(prefix));
}

export function isNeverCached(url: string): boolean {
	const path = pathOf(url);
	return NEVER_CACHED.some((pattern) => pattern.test(path));
}

/** Partition où lire et écrire cette lecture, ou `undefined` si elle ne doit pas toucher le cache. */
export function partitionFor(url: string): CachePartition | undefined {
	if (isNeverCached(url)) return undefined;
	if (isPublicRead(url)) return { instance: context.instance, account: ANONYMOUS };
	if (context.account !== null && context.accountCacheEnabled) {
		return { instance: context.instance, account: context.account };
	}
	return undefined;
}

/** Une réponse marquée `X-Offline-Cache: deny` n'est jamais écrite dans un navigateur (SEC-15). */
export function responseAllowsCache(headers: Headers, client: 'web' | 'app'): boolean {
	return !(client === 'web' && headers.get(OFFLINE_CACHE_HEADER)?.trim().toLowerCase() === 'deny');
}
