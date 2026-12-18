/**
 * Service worker de l'interface (docs/ARCHITECTURE.md §4.4, SEC-15).
 *
 * - Met en cache UNIQUEMENT les fichiers listés à la construction (`immutable`, `assets`) et la
 *   page de repli `200.html` ; répond par `200.html` à toute navigation, en ligne comme hors ligne.
 * - N'intercepte JAMAIS `/api/` : les données hors ligne relèvent du cache IndexedDB de la couche
 *   réseau (`src/lib/offline/cache.ts`), cloisonné par instance et par compte.
 * - Changement de version : le nouveau service worker prend la main tout de suite et supprime
 *   l'ancien cache ; la page ouverte fait un chargement complet à sa prochaine navigation
 *   (`src/lib/offline/service-worker.ts`).
 * - Coupe-circuit : si `GET /api/instance` annonce `serviceWorker: off`, il se désinscrit, vide
 *   ses caches et recharge les pages ouvertes. C'est sa seule requête vers l'API, et elle n'est
 *   jamais mise en cache.
 */
import { version } from '$app/env';
import { assets, immutable } from '$app/manifest';
import { self as sw } from '$app/service-worker';

const CACHE_PREFIX = 'conventionist-shell-';
const CACHE = `${CACHE_PREFIX}${version}`;
const FALLBACK = '/200.html';
/** Lu à l'exécution par la couche réseau : toujours rafraîchi quand le réseau répond. */
const NETWORK_FIRST = new Set(['/instance.json']);
// Les chemins du manifeste sont relatifs à la racine (`_app/immutable/…`) : on les rend absolus,
// pour les comparer au chemin des requêtes.
const ASSETS = [
	...new Set([...immutable, ...assets].map((file) => `/${file.path.replace(/^\/+/, '')}`)).add(
		FALLBACK
	)
];
const KILL_SWITCH_INTERVAL_MS = 60_000;

sw.addEventListener('install', (event) => {
	event.waitUntil(
		caches
			.open(CACHE)
			.then((cache) => cache.addAll(ASSETS))
			.then(() => sw.skipWaiting())
	);
});

sw.addEventListener('activate', (event) => {
	event.waitUntil(
		caches
			.keys()
			.then((keys) =>
				Promise.all(
					keys
						.filter((key) => key.startsWith(CACHE_PREFIX) && key !== CACHE)
						.map((key) => caches.delete(key))
				)
			)
			.then(() => sw.clients.claim())
	);
});

async function fromCache(path: string): Promise<Response | undefined> {
	const cache = await caches.open(CACHE);
	return cache.match(path);
}

async function networkFirst(request: Request, path: string): Promise<Response> {
	try {
		const response = await fetch(request);
		if (response.ok) {
			const cache = await caches.open(CACHE);
			await cache.put(path, response.clone());
		}
		return response;
	} catch (error) {
		const cached = await fromCache(path);
		if (cached) return cached;
		throw error;
	}
}

async function apiBaseUrl(): Promise<string> {
	try {
		const response = (await fromCache('/instance.json')) ?? (await fetch('/instance.json'));
		const config: unknown = await response.json();
		if (typeof config === 'object' && config !== null && 'apiBaseUrl' in config) {
			return typeof config.apiBaseUrl === 'string' ? config.apiBaseUrl.replace(/\/+$/, '') : '';
		}
	} catch {
		// Même origine par défaut.
	}
	return '';
}

let lastKillSwitchCheck = 0;

/** Coupe-circuit (SEC-15). Sans réponse lisible, rien ne change. */
async function checkKillSwitch(): Promise<void> {
	const now = Date.now();
	if (now - lastKillSwitchCheck < KILL_SWITCH_INTERVAL_MS) return;
	lastKillSwitchCheck = now;

	try {
		const response = await fetch(`${await apiBaseUrl()}/api/instance`, {
			headers: { Accept: 'application/ld+json', 'X-Conventionist-Client': 'web' },
			cache: 'no-store'
		});
		if (!response.ok) return;
		const info: unknown = await response.json();
		if (typeof info !== 'object' || info === null || !('serviceWorker' in info)) return;
		if (info.serviceWorker !== 'off') return;

		await sw.registration.unregister();
		const keys = await caches.keys();
		await Promise.all(
			keys.filter((key) => key.startsWith(CACHE_PREFIX)).map((key) => caches.delete(key))
		);
		const clients = await sw.clients.matchAll({ type: 'window' });
		await Promise.all(clients.map((client) => client.navigate(client.url).catch(() => null)));
	} catch {
		// Hors ligne ou API injoignable : le service worker continue de servir l'interface.
	}
}

sw.addEventListener('fetch', (event) => {
	const { request } = event;
	if (request.method !== 'GET') return;

	const url = new URL(request.url);
	if (url.origin !== sw.location.origin) return;
	if (url.pathname === '/api' || url.pathname.startsWith('/api/')) return;

	if (request.mode === 'navigate') {
		event.waitUntil(checkKillSwitch());
		// Application monopage : toute navigation reçoit la page de repli, en ligne comme hors ligne.
		event.respondWith(fromCache(FALLBACK).then((cached) => cached ?? fetch(request)));
		return;
	}

	if (NETWORK_FIRST.has(url.pathname)) {
		event.respondWith(networkFirst(request, url.pathname));
		return;
	}

	if (ASSETS.includes(url.pathname)) {
		event.respondWith(fromCache(url.pathname).then((cached) => cached ?? fetch(request)));
	}
});
