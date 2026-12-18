import { collection, distinct } from '#lib/ui/list/hydra.ts';

/** Plafond de pages lues d'affilée : 500 éléments, bien au-delà de l'usage d'une personne. */
const MAX_PAGES = 5;
export const PAGE_SIZE = 100;

/** Lit toutes les pages d'une liste personnelle (la pagination de l'API est obligatoire, RT-08). */
export async function allPages<T>(
	read: (params: { page: number; itemsPerPage: number }) => Promise<unknown>
): Promise<T[]> {
	const items: T[] = [];
	for (let page = 1; page <= MAX_PAGES; page += 1) {
		const { member, totalItems } = collection<T>(await read({ page, itemsPerPage: PAGE_SIZE }));
		items.push(...member);
		if (member.length === 0 || items.length >= totalItems) break;
	}
	return distinct(items);
}
