/**
 * Session de l'application : les mêmes opérations que le site (le transport les confie aux commandes
 * natives), plus ce que seule la coquille sait — y a-t-il un jeton, et comment l'effacer sans réseau.
 */
import { native } from '#lib/instances/native.ts';
import { apiSessionGateway } from './api-gateway.ts';
import type { SessionGateway } from './types.ts';

export const tauriSessionGateway: SessionGateway = {
	...apiSessionGateway,

	async fetchAccount() {
		// Sans jeton, inutile d'interroger l'instance ; hors ligne, le compte mémorisé ne doit pas
		// rouvrir une session dont le jeton a disparu.
		if (!(await native.sessionState()).loggedIn) return null;
		return apiSessionGateway.fetchAccount();
	},

	async forgetLocalCredentials() {
		await native.forgetSession();
	},

	async revocationPending() {
		await native.flushRevocations();
		return (await native.sessionState()).revocationPending;
	}
};
