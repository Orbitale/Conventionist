/** Collection Hydra de l'API (ARCHITECTURE §3.2) : `member`, `totalItems`. */
export type HydraCollection<T> = {
	member: T[];
	totalItems: number;
};

/** Lit défensivement une collection (réponse du client généré). */
export function collection<T>(data: unknown): HydraCollection<T> {
	const raw = (typeof data === 'object' && data !== null ? data : {}) as {
		member?: unknown;
		totalItems?: unknown;
	};
	const member = Array.isArray(raw.member) ? (raw.member as T[]) : [];
	return {
		member,
		totalItems: typeof raw.totalItems === 'number' ? raw.totalItems : member.length
	};
}

/**
 * Éléments sans doublon d'identifiant, dans l'ordre. Une ligne ajoutée pendant qu'une liste est lue
 * page par page décale les suivantes : la dernière d'une page revient en tête de la suivante, et un
 * `{#each}` à clé refuse deux fois la même (toute la page échouerait).
 */
export function distinct<T>(items: T[]): T[] {
	const seen = new Set<unknown>();
	return items.filter((item) => {
		const id = (item as { id?: unknown } | null)?.id;
		if (id === undefined || id === null) return true;
		if (seen.has(id)) return false;
		seen.add(id);
		return true;
	});
}
