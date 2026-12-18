/**
 * Lecture d'API réactive pour une page ou un composant (FS HL-02, HL-03, RT-05).
 *
 *     const events = createQuery(() => api(listEvents({ page: list.page })));
 *     …
 *     <QueryView query={events}>{#snippet children(data)}…{/snippet}</QueryView>
 *
 * - `load` est relancé quand une valeur réactive qu'il lit change (paramètres d'URL, filtres…) ;
 * - il est réémis à chaque retour en ligne (FS HL-03) ;
 * - `offlineUnavailable` signale une lecture absente du cache hors ligne : `QueryView` affiche
 *   alors le composant « non disponible hors ligne ».
 *
 * À créer pendant l'initialisation d'un composant (il utilise `$effect`).
 */
import { untrack } from 'svelte';
import { network } from '#lib/offline/network.svelte.ts';
import { OfflineError } from './errors.ts';

export type Query<T> = {
	/** Dernière donnée reçue ; conservée pendant un rechargement. */
	readonly data: T | undefined;
	readonly error: unknown;
	readonly loading: boolean;
	/** Vrai tant qu'aucune donnée n'a encore été reçue. */
	readonly pending: boolean;
	readonly offlineUnavailable: boolean;
	/** Relance la lecture (après une écriture, ou sur « Réessayer »). */
	reload(): Promise<void>;
};

export function createQuery<T>(load: () => Promise<T>): Query<T> {
	let data = $state.raw<T | undefined>(undefined);
	let error = $state.raw<unknown>(undefined);
	let loading = $state(true);
	let loaded = $state(false);
	let run = 0;

	async function execute(promise: Promise<T>): Promise<void> {
		const current = ++run;
		loading = true;
		try {
			const value = await promise;
			if (current !== run) return;
			data = value;
			error = undefined;
			loaded = true;
		} catch (caught) {
			if (current !== run) return;
			error = caught;
		} finally {
			if (current === run) loading = false;
		}
	}

	$effect(() => {
		// Dépendances : ce que lit `load` de façon synchrone, et le compteur de retours en ligne.
		void network.epoch;
		let promise: Promise<T>;
		try {
			promise = load();
		} catch (caught) {
			promise = Promise.reject(caught);
		}
		untrack(() => void execute(promise));
	});

	return {
		get data() {
			return data;
		},
		get error() {
			return error;
		},
		get loading() {
			return loading;
		},
		get pending() {
			return !loaded && error === undefined;
		},
		get offlineUnavailable() {
			return error instanceof OfflineError && error.reason === 'not-cached';
		},
		reload: () => execute(load())
	};
}
