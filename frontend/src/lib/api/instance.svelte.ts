/**
 * Informations publiques de l'instance (`GET /api/instance`, FS INST-08), partagées par les mises
 * en page : nom, logo, langues, démonstration, coupe-circuit du service worker.
 */
import { getInstance } from './generated/endpoints/instance/instance.ts';
import type { InstanceJsonld } from './generated/model/index.ts';
import { api } from './errors.ts';

/** Description publique de l'instance, telle que la type le client généré. */
export type InstanceInfo = InstanceJsonld;

const state = $state<{ info: InstanceInfo | null }>({ info: null });
let pending: Promise<InstanceInfo | null> | undefined;

export const instance = {
	get info(): InstanceInfo | null {
		return state.info;
	}
};

/** Charge (une fois) la description de l'instance ; `null` si elle est injoignable et absente du cache. */
export function loadInstance(force = false): Promise<InstanceInfo | null> {
	if (force) pending = undefined;
	pending ??= api(getInstance())
		.then((info: InstanceInfo) => {
			state.info = info;
			return info;
		})
		.catch(() => {
			pending = undefined;
			return state.info;
		});
	return pending;
}

/** Tests uniquement. */
export function resetInstanceForTests(): void {
	state.info = null;
	pending = undefined;
}
