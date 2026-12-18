/**
 * État réseau partagé (docs/ARCHITECTURE.md §4.4, FS §4.13 « définition observable »).
 *
 * Hors ligne = `navigator.onLine` faux, OU une requête sans aucune réponse HTTP (erreur réseau ou
 * délai de 8 s). Une réponse 4xx / 5xx n'est PAS un état hors ligne.
 * Retour en ligne = évènement `online` du navigateur, OU sonde `GET /api/instance` réussie, émise
 * toutes les 30 s tant que l'application est hors ligne.
 *
 * Cet état pilote le bandeau, la désactivation des écritures et la réémission des lectures.
 */
export const OFFLINE_TIMEOUT_MS = 8_000;
export const PROBE_INTERVAL_MS = 30_000;

type Listener = (online: boolean) => void;

function browserOnline(): boolean {
	return typeof navigator === 'undefined' || navigator.onLine !== false;
}

let onlineNow = browserOnline();

const state = $state({
	online: onlineNow,
	/** Incrémenté à chaque retour en ligne : les lectures de la page s'y abonnent pour se réémettre. */
	epoch: 0
});

// eslint-disable-next-line svelte/prefer-svelte-reactivity -- registre interne, jamais lu par l'interface
const listeners = new Set<Listener>();
let probe: (() => Promise<boolean>) | undefined;
let probeTimer: ReturnType<typeof setInterval> | undefined;
let probing = false;

/**
 * Lecture NON réactive, pour le code qui n'est pas de l'affichage (couche réseau, session,
 * préchargement). Indispensable dans `http()` : lu de façon réactive, l'état réseau deviendrait une
 * dépendance de chaque `createQuery`, qui se relancerait (et perdrait sa donnée) au passage hors ligne.
 */
export function isOnline(): boolean {
	return onlineNow;
}

/** Lecture réactive de l'état, pour l'affichage (bandeau, boutons désactivés). */
export const network = {
	get online(): boolean {
		return state.online;
	},
	get epoch(): number {
		return state.epoch;
	}
};

function setOnline(online: boolean): void {
	if (onlineNow === online) return;
	onlineNow = online;
	state.online = online;
	if (online) {
		state.epoch += 1;
		stopProbing();
	} else {
		startProbing();
	}
	for (const listener of [...listeners]) listener(online);
}

/** Une requête n'a obtenu aucune réponse HTTP : l'application passe hors ligne. */
export function reportNetworkFailure(): void {
	setOnline(false);
}

/**
 * Une réponse HTTP (quel que soit son statut) a été reçue : l'application est en ligne. Sauf si le
 * navigateur se sait hors ligne : c'est alors une réponse arrivée juste avant la coupure.
 */
export function reportNetworkSuccess(): void {
	if (!browserOnline()) return;
	setOnline(true);
}

/** Abonnement hors composant ; rend la fonction de désabonnement. */
export function onNetworkChange(listener: Listener): () => void {
	listeners.add(listener);
	return () => listeners.delete(listener);
}

async function runProbe(): Promise<void> {
	if (!probe || probing || onlineNow) return;
	probing = true;
	try {
		if (await probe()) setOnline(true);
	} catch {
		// Toujours hors ligne : la prochaine sonde réessaiera.
	} finally {
		probing = false;
	}
}

function startProbing(): void {
	if (probeTimer !== undefined || !probe) return;
	probeTimer = setInterval(() => void runProbe(), PROBE_INTERVAL_MS);
}

function stopProbing(): void {
	if (probeTimer === undefined) return;
	clearInterval(probeTimer);
	probeTimer = undefined;
}

/**
 * Branche l'état sur le navigateur. `probeFn` émet `GET /api/instance` SANS passer par le cache
 * et rend vrai si une réponse HTTP est arrivée. Rend la fonction d'arrêt.
 */
export function startNetworkMonitor(
	probeFn: () => Promise<boolean>,
	target:
		Pick<EventTarget, 'addEventListener' | 'removeEventListener'> | undefined = typeof window ===
	'undefined'
		? undefined
		: window
): () => void {
	probe = probeFn;
	const goOnline = () => setOnline(true);
	const goOffline = () => setOnline(false);
	target?.addEventListener('online', goOnline);
	target?.addEventListener('offline', goOffline);

	if (!browserOnline()) setOnline(false);
	if (!onlineNow) startProbing();

	return () => {
		target?.removeEventListener('online', goOnline);
		target?.removeEventListener('offline', goOffline);
		stopProbing();
		probe = undefined;
	};
}

/** Tests uniquement : remet l'état à « en ligne », sans abonné ni sonde. */
export function resetNetworkForTests(online = true): void {
	stopProbing();
	probe = undefined;
	probing = false;
	listeners.clear();
	onlineNow = online;
	state.online = online;
	state.epoch = 0;
}
