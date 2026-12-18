/**
 * Ré-authentification (SEC-24) : certaines actions exigent le mot de passe (et le TOTP s'il est
 * actif) saisi depuis moins de 10 minutes. L'API répond alors 403 `reauthentication_required`.
 *
 *     await withReauthentication(() => api(deleteMyAccount()));
 *
 * ouvre la modale (`ReauthModal`, montée par les mises en page), puis rejoue l'action une fois.
 */
import { ForbiddenError } from '#lib/api/errors.ts';
import { onAccountForgotten } from './personal-state.ts';
import { getSessionGateway } from './session.svelte.ts';

const state = $state({ open: false, busy: false, failed: false });
let waiting: Array<(confirmed: boolean) => void> = [];

export const reauth = {
	get open(): boolean {
		return state.open;
	},
	get busy(): boolean {
		return state.busy;
	},
	/** Vrai après un mot de passe ou un code refusé. */
	get failed(): boolean {
		return state.failed;
	}
};

/** Ouvre la modale ; rend vrai une fois la ré-authentification réussie, faux si elle est annulée. */
export function requestReauthentication(): Promise<boolean> {
	state.open = true;
	state.failed = false;
	return new Promise((resolve) => waiting.push(resolve));
}

function settle(confirmed: boolean): void {
	state.open = false;
	state.busy = false;
	state.failed = false;
	const resolvers = waiting;
	waiting = [];
	for (const resolve of resolvers) resolve(confirmed);
}

export function cancelReauthentication(): void {
	settle(false);
}

// La demande d'un compte ne se confirme pas avec le mot de passe du suivant.
onAccountForgotten(cancelReauthentication);

/** Appelé par la modale. Lève si la couche réseau lève (hors ligne, trop de tentatives). */
export async function submitReauthentication(password: string, totp?: string): Promise<boolean> {
	state.busy = true;
	try {
		const accepted = await getSessionGateway().reauthenticate({
			password,
			...(totp ? { totp } : {})
		});
		if (accepted) settle(true);
		else state.failed = true;
		return accepted;
	} finally {
		state.busy = false;
	}
}

/** Exécute `action` ; si l'API exige une ré-authentification, la demande puis rejoue l'action. */
export async function withReauthentication<T>(action: () => Promise<T>): Promise<T> {
	try {
		return await action();
	} catch (error) {
		if (!(error instanceof ForbiddenError) || !error.reauthenticationRequired) throw error;
		if (!(await requestReauthentication())) throw error;
		return action();
	}
}
