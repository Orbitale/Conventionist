/**
 * Transport de la couche réseau (docs/ARCHITECTURE.md §4.3, §4.5) : la seule chose qui sait
 * « envoyer une requête ». Deux implémentations :
 *
 * - `browserTransport` (ici) : `fetch` du navigateur, session par cookie `__Host-` (SEC-11) ;
 * - transport Tauri (`tauri-transport.ts`) : commande native `api_request`, qui ajoute elle-même le jeton
 *   de l'instance active et refuse toute autre origine (SEC-20). Il s'installe par
 *   `setTransport()` au démarrage de l'application, avant la première requête.
 *
 * Un transport ne gère ni cache, ni erreurs, ni état hors ligne : il rend une `Response`, ou
 * rejette s'il n'obtient aucune réponse HTTP (erreur réseau, abandon).
 */
export type TransportOptions = {
	/**
	 * Délai sans réponse choisi par la couche réseau. `init.signal` le porte déjà : seul un transport
	 * qui a ses propres délais (natif) a besoin de le connaître.
	 */
	timeoutMs?: number;
};

export interface Transport {
	/** Valeur de l'en-tête `X-Conventionist-Client` (SEC-13). */
	readonly client: 'web' | 'app';
	/**
	 * `url` est absolue, ou relative à l'origine du site (`/api/…`, `/instance.json`).
	 * `init.signal` porte le délai de la couche réseau : le transport doit l'honorer.
	 */
	request(url: string, init: RequestInit, options?: TransportOptions): Promise<Response>;
}

function isCrossOrigin(url: string): boolean {
	if (!/^https?:\/\//i.test(url) || typeof location === 'undefined') return false;
	try {
		return new URL(url).origin !== location.origin;
	} catch {
		return false;
	}
}

/** `fetch` du navigateur. Le cookie de session n'est joint qu'aux requêtes vers l'API. */
export const browserTransport: Transport = {
	client: 'web',
	request(url, init) {
		return fetch(url, {
			// Variante « deux origines » (SEC-27) : le cookie doit suivre vers l'origine de l'API.
			credentials: isCrossOrigin(url) ? 'include' : 'same-origin',
			...init
		});
	}
};

let current: Transport = browserTransport;

/** Remplace le transport (Tauri, tests). `undefined` rétablit celui du navigateur. */
export function setTransport(next: Transport | undefined): void {
	current = next ?? browserTransport;
}

export function getTransport(): Transport {
	return current;
}
