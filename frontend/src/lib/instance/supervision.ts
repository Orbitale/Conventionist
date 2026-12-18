/** Supervision des lieux et des évènements (FS INST-06). Fonctions pures. */
export type Supervised = {
	id: string;
	name: string;
	/** Précisions déjà traduites : ville, dates, états… */
	details: string[];
	activeManagers: number;
	/** Page de l'objet, et page où inviter un gestionnaire. */
	to: string;
	managersTo: string;
};

const fold = (text: string) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();

/** Objets sans gestionnaire actif d'abord, puis par nom ; recherche sans accent ni casse. */
export function supervise(
	items: readonly Supervised[],
	{ search, orphansOnly }: { search: string; orphansOnly: boolean }
): Supervised[] {
	const wanted = fold(search.trim());
	return items
		.filter(({ name }) => fold(name).includes(wanted))
		.filter(({ activeManagers }) => !orphansOnly || activeManagers === 0)
		.sort(
			(a, b) =>
				Number(a.activeManagers > 0) - Number(b.activeManagers > 0) || a.name.localeCompare(b.name)
		);
}
