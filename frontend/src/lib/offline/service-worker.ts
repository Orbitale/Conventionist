import { dev } from '$app/env';
import { loadInstance } from '#lib/api/instance.svelte.ts';
import { isTauri } from '#lib/instances/platform.ts';

const SHELL_CACHE_PREFIX = 'conventionist-shell-';

let updateWaiting = false;

/**
 * Vrai quand une nouvelle version de l'interface a pris la main pendant que cette page était
 * ouverte : la prochaine navigation doit être un rechargement complet, pour ne pas mélanger des
 * fragments de deux versions (ARCHITECTURE §4.4). Voir `fullReloadIfUpdated`.
 */
export function interfaceUpdated(): boolean {
	return updateWaiting;
}

/**
 * À appeler dans `beforeNavigate` : si l'interface a changé de version, remplace la navigation
 * interne par un chargement complet de la page visée. Rend vrai si la navigation a été reprise.
 */
export function fullReloadIfUpdated(navigation: {
	willUnload: boolean;
	to: { url: URL } | null;
	cancel: () => void;
}): boolean {
	if (!updateWaiting || navigation.willUnload || !navigation.to) return false;
	navigation.cancel();
	location.assign(navigation.to.url.href);
	return true;
}

/** Coupe-circuit (SEC-15) : désinscrit le service worker et supprime ses caches. */
export async function unregisterServiceWorker(): Promise<void> {
	if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) return;
	try {
		const registrations = await navigator.serviceWorker.getRegistrations();
		await Promise.all(registrations.map((registration) => registration.unregister()));
		if (typeof caches !== 'undefined') {
			const keys = await caches.keys();
			await Promise.all(
				keys.filter((key) => key.startsWith(SHELL_CACHE_PREFIX)).map((key) => caches.delete(key))
			);
		}
	} catch {
		// Rien de plus à faire : sans service worker, le site fonctionne en ligne.
	}
}

/**
 * Enregistrement MANUEL du service worker (docs/ARCHITECTURE.md §4.4) : jamais en développement,
 * jamais dans Tauri, et jamais si `GET /api/instance` annonce `serviceWorker: off` (dans ce cas
 * il est désinscrit). Le service worker applique lui aussi ce coupe-circuit, pour le cas où le
 * JavaScript de la page ne démarrerait plus.
 */
export async function registerServiceWorker(): Promise<ServiceWorkerRegistration | undefined> {
	if (dev || isTauri() || !('serviceWorker' in navigator)) return undefined;

	const info = await loadInstance();
	if (info?.serviceWorker === 'off') {
		await unregisterServiceWorker();
		return undefined;
	}

	try {
		const controlled = navigator.serviceWorker.controller !== null;
		navigator.serviceWorker.addEventListener('controllerchange', () => {
			// Première prise en main d'une page sans service worker : pas un changement de version.
			if (controlled) updateWaiting = true;
		});
		return await navigator.serviceWorker.register('/service-worker.js', {
			scope: '/',
			updateViaCache: 'none'
		});
	} catch {
		// Sans service worker, le site fonctionne en ligne : rien à signaler à l'utilisateur.
		return undefined;
	}
}
