/**
 * Instances enregistrées dans l'application (FS MOB-02 à MOB-04, SEC-20). Le registre est natif ;
 * ceci n'en est que la copie affichée. Sans objet dans le navigateur (état vide).
 */
import { base64ToBytes } from '#lib/api/base64.ts';
import { ANONYMOUS, keepInstances, readEntry, writeEntry } from '#lib/offline/cache.ts';
import { forgetInstanceMemo } from '#lib/session/local-memo.ts';
import {
	native,
	type InlineImage,
	type InstancesState,
	type InstanceView,
	type SessionState
} from './native.ts';

const state = $state<InstancesState & { tokenStorage: SessionState['storage'] }>({
	activeId: null,
	instances: [],
	clientVersion: '',
	tokenStorage: 'keyring'
});

export const instances = {
	get all(): InstanceView[] {
		return state.instances;
	},
	get active(): InstanceView | undefined {
		return state.instances.find((instance) => instance.id === state.activeId);
	},
	get clientVersion(): string {
		return state.clientVersion;
	},
	/**
	 * `memory` : la session ne survivra pas à la fermeture (ordinateur sans trousseau) ;
	 * `private_file` : elle est gardée sans le chiffrement du système (coffre Android défaillant).
	 */
	get tokenStorage(): SessionState['storage'] {
		return state.tokenStorage;
	}
};

function apply(next: InstancesState): void {
	state.activeId = next.activeId;
	state.instances = next.instances;
	state.clientVersion = next.clientVersion;
}

export async function loadInstances(): Promise<void> {
	apply(await native.listInstances());
	state.tokenStorage = (await native.sessionState()).storage;
	// Retrait interrompu, ou réponse arrivée pendant un retrait : rien ne reste d'une autre instance.
	await keepInstances(state.instances.map((instance) => instance.origin));
}

/** Relit nom, logo et versions de l'instance active ; sans réseau, garde les derniers connus. */
export async function refreshActiveInstance(): Promise<void> {
	if (state.activeId === null) return;
	try {
		const fresh = await native.refreshInstance();
		state.instances = state.instances.map((known) => (known.id === fresh.id ? fresh : known));
	} catch {
		// Hors ligne, ou instance momentanément en panne : la couche réseau le dit déjà.
	}
}

/**
 * Repart d'une page neuve : aucun état en mémoire (données affichées, session, brouillons) ne passe
 * d'une instance à l'autre. L'historique d'avant ne doit plus être atteint par le bouton Retour.
 */
function restart(): void {
	try {
		sessionStorage.clear();
		sessionStorage.setItem(HISTORY_FLOOR_KEY, String(historyIndex()));
	} catch {
		// Sans stockage de session, le bouton Retour peut revenir sur une page « introuvable ».
	}
	location.replace('/');
}

const HISTORY_FLOOR_KEY = 'conventionist:history-floor';

type NavigationApi = { currentEntry?: { index: number } | null };

export function historyIndex(): number {
	const navigation = (globalThis as { navigation?: NavigationApi }).navigation;
	return navigation?.currentEntry?.index ?? 0;
}

/** Première page de l'instance courante : le bouton Retour ne va pas au-delà. */
export function atHistoryFloor(): boolean {
	const floor = Number(sessionStorage.getItem(HISTORY_FLOOR_KEY) ?? 0);
	return historyIndex() <= floor;
}

export async function openInstance(id: string): Promise<void> {
	await native.selectInstance(id);
	restart();
}

/** Enregistre l'instance et l'ouvre. */
export async function addInstance(url: string): Promise<void> {
	const added = await native.addInstance(url);
	await openInstance(added.id);
}

export async function renameInstance(id: string, name: string): Promise<void> {
	await native.renameInstance(id, name);
	apply(await native.listInstances());
}

/** Retire l'instance : jeton purgé (révoqué dès que possible), cache et mémoire du compte effacés. */
export async function removeInstance(instance: InstanceView): Promise<void> {
	const wasActive = instance.id === state.activeId;
	// Le registre d'abord : la coquille refuse alors toute requête encore en route vers elle.
	apply(await native.removeInstance(instance.id));
	forgetInstanceMemo(instance.origin);
	await keepInstances(state.instances.map((known) => known.origin));
	if (wasActive) restart();
}

export function imageBlob(image: InlineImage): Blob {
	return new Blob([base64ToBytes(image.base64)], { type: image.mimeType });
}

/** Logo d'une instance enregistrée, gardé en cache public pour l'afficher sans réseau. */
export async function loadLogo(instance: InstanceView): Promise<Blob | null> {
	if (!instance.logoPath) return null;
	const partition = { instance: instance.origin, account: ANONYMOUS };
	const image = await native.instanceLogo(instance.id).catch(() => null);
	if (image) {
		const body = imageBlob(image);
		await writeEntry(partition, instance.logoPath, { contentType: image.mimeType, body });
		return body;
	}
	const cached = await readEntry(partition, instance.logoPath);
	return cached?.body instanceof Blob ? cached.body : null;
}
