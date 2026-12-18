/**
 * À quel compte s'adressent les requêtes de CET onglet (SEC-15).
 *
 * Tous les onglets partagent le cookie de session, mais chacun garde en mémoire le compte qu'il
 * affiche. Chaque connexion ou déconnexion inscrit donc une marque aléatoire dans `localStorage` :
 * une marque inconnue veut dire qu'un autre onglet a changé de session, et rien ne part ni n'entre
 * dans le cache avant que la session (`session.svelte.ts`) ait vérifié le compte.
 *
 * La marque ne dit rien du compte : ni identifiant, ni jeton.
 */
import { cacheGeneration } from '#lib/offline/policy.ts';
import { AccountChangedError } from './errors.ts';

export const SESSION_MARK_KEY = 'conventionist:session-mark';
const MAX_CHECKS = 3;

/** Sans stockage (navigation privée stricte), chaque onglet ne connaît que ses propres changements. */
let memory: string | null = null;

export function readSessionMark(): string | null {
	try {
		return globalThis.localStorage?.getItem(SESSION_MARK_KEY) ?? memory;
	} catch {
		return memory;
	}
}

let known = readSessionMark();
let frozen = false;
let check: (() => Promise<void>) | undefined;
let checking: Promise<void> | undefined;

/** La session vient de changer dans cet onglet : les autres doivent vérifier la leur. */
export function announceSessionChange(): void {
	known = memory = crypto.randomUUID();
	try {
		globalThis.localStorage?.setItem(SESSION_MARK_KEY, known);
	} catch {
		// Les autres onglets ne partagent pas non plus ce stockage.
	}
}

/** Cet onglet a vérifié le compte qui correspond à `mark`. */
export function adoptSessionMark(mark: string | null = readSessionMark()): void {
	known = mark;
}

export function knownSessionMark(): string | null {
	return known;
}

/** Bloque les requêtes de compte : la page montre encore un compte qui n'est plus celui du cookie. */
export function freezeRequests(value: boolean): void {
	frozen = value;
}

/** Branché par la session : vérifie le compte réel, puis adopte la marque ou gèle les requêtes. */
export function setIdentityCheck(next: (() => Promise<void>) | undefined): void {
	check = next;
}

/** À attendre avant toute requête de compte. Lève si elle partirait sous un autre compte. */
export async function ensureIdentity(): Promise<void> {
	for (let turn = 0; readSessionMark() !== known; turn += 1) {
		if (!check) {
			adoptSessionMark();
			break;
		}
		if (turn >= MAX_CHECKS) throw new AccountChangedError();
		checking ??= check().finally(() => (checking = undefined));
		await checking;
	}
	if (frozen) throw new AccountChangedError();
}

/** Fige l'identité au départ d'une requête ; la fonction rendue dit si elle vaut encore. */
export function captureIdentity(): () => boolean {
	const mark = known;
	const generation = cacheGeneration();
	return () => readSessionMark() === mark && known === mark && cacheGeneration() === generation;
}
