/**
 * Mémoire locale de la session (ARCHITECTURE §4.4 « démarrage hors ligne », SEC-11, SEC-15).
 *
 * - dernier compte connecté et sa réponse `GET /api/me`, pour choisir la partition de cache quand
 *   l'application démarre hors ligne ; écrit SEULEMENT si le cache des espaces connectés est actif
 *   (appareil personnel, ou application mobile) ;
 * - drapeau « déconnexion à révoquer » : la déconnexion faite hors ligne est envoyée au serveur au
 *   retour du réseau (FS HL-04).
 *
 * Jamais de jeton ni de mot de passe ici : `localStorage` est lisible par le JavaScript.
 */
import type { Account } from './types.ts';

const ACCOUNT_KEY = 'conventionist:last-account';
const PENDING_LOGOUT_KEY = 'conventionist:pending-logout';

/**
 * Application : une mémoire PAR instance (FS MOB-03), sinon passer de A à B ferait oublier le compte
 * de A au démarrage hors ligne suivant. Dans le navigateur, une seule instance : clés sans suffixe.
 */
let scope = '';

export function setMemoScope(instance: string | null): void {
	scope = instance === null ? '' : `:${instance}`;
}

/** Oublie le compte d'une instance retirée de l'application. */
export function forgetInstanceMemo(instance: string): void {
	try {
		storage()?.removeItem(`${ACCOUNT_KEY}:${instance}`);
		storage()?.removeItem(`${PENDING_LOGOUT_KEY}:${instance}`);
	} catch {
		// Rien à effacer.
	}
}

export type AccountMemo = {
	/** Origine exacte de l'instance à laquelle ce compte appartient. */
	instance: string;
	account: Account;
	personalDevice: boolean;
};

function storage(): Storage | undefined {
	try {
		return globalThis.localStorage;
	} catch {
		return undefined;
	}
}

export function readAccountMemo(instance: string): AccountMemo | null {
	try {
		const raw = storage()?.getItem(ACCOUNT_KEY + scope);
		if (!raw) return null;
		const memo = JSON.parse(raw) as Partial<AccountMemo>;
		if (memo.instance !== instance || typeof memo.account?.id !== 'string') return null;
		return {
			instance: memo.instance,
			account: memo.account,
			personalDevice: memo.personalDevice === true
		};
	} catch {
		return null;
	}
}

export function writeAccountMemo(memo: AccountMemo): void {
	try {
		storage()?.setItem(ACCOUNT_KEY + scope, JSON.stringify(memo));
	} catch {
		// Stockage plein ou indisponible : pas de démarrage hors ligne connecté, rien de plus.
	}
}

export function clearAccountMemo(): void {
	try {
		storage()?.removeItem(ACCOUNT_KEY + scope);
	} catch {
		// Rien à effacer.
	}
}

/** Sans stockage, la révocation à faire n'est retenue que le temps de la page. */
let pendingInMemory = false;

export function hasPendingLogout(): boolean {
	try {
		return storage()?.getItem(PENDING_LOGOUT_KEY + scope) === '1' || pendingInMemory;
	} catch {
		return pendingInMemory;
	}
}

export function setPendingLogout(pending: boolean): void {
	try {
		const store = storage();
		if (pending) store?.setItem(PENDING_LOGOUT_KEY + scope, '1');
		else store?.removeItem(PENDING_LOGOUT_KEY + scope);
		pendingInMemory = pending && !store;
	} catch {
		pendingInMemory = pending;
	}
}
