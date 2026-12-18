/**
 * Ce qu'un compte laisse hors du cache hors ligne et qui ne doit pas atteindre la personne suivante :
 * effacé à la déconnexion, à la fin de session et au changement de compte (SEC-15).
 *
 * Un visiteur qui se connecte, lui, garde sa proposition commencée et son invitation : elles sont à lui.
 */
import { forgetInvitation } from '#lib/account/invitation-memo.ts';
import { clearProposalDraft } from '#lib/activities/draft.ts';

const cleaners = new Set<() => void>([clearProposalDraft, forgetInvitation]);

/** Déclare un état en mémoire propre au compte (module qui survit à la navigation). */
export function onAccountForgotten(clear: () => void): void {
	cleaners.add(clear);
}

export function forgetPersonalState(): void {
	for (const clear of cleaners) clear();
}
