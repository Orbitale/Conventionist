/**
 * Entrées de cache utilisées par la page courante (FS HL-03) : le bandeau hors ligne affiche la
 * date la plus ancienne. Remis à zéro à chaque navigation et à chaque retour en ligne.
 */
const state = $state<{ oldest: number | null; count: number }>({ oldest: null, count: 0 });

export const cacheUsage = {
	/** Horodatage de la plus ancienne entrée de cache servie à la page, ou `null`. */
	get oldest(): number | null {
		return state.oldest;
	},
	get count(): number {
		return state.count;
	}
};

export function recordCacheHit(storedAt: number): void {
	state.count += 1;
	state.oldest = state.oldest === null ? storedAt : Math.min(state.oldest, storedAt);
}

export function resetCacheUsage(): void {
	state.oldest = null;
	state.count = 0;
}
