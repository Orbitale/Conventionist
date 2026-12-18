/** Lectures communes des écrans d'un évènement. */
import { api } from '#lib/api/errors.ts';
import { listVenueLocations } from '#lib/api/generated/endpoints/venue/venue.ts';
import type { LocationNodeJsonld } from '#lib/api/generated/model/index.ts';
import { collection, distinct, type HydraCollection } from '#lib/ui/list/hydra.ts';

/** Arbre des emplacements du lieu de l'évènement (lecture bornée ouverte à ses gestionnaires). */
export async function fetchLocations(venueId: string): Promise<LocationNodeJsonld[]> {
	return collection<LocationNodeJsonld>(await api(listVenueLocations(venueId))).member;
}

export const PAGE_SIZE = 100;
const MAX_PAGES = 50;

/** Lit toutes les pages d'une collection (impressions, choix dans une liste). */
export async function fetchAll<T>(
	load: (page: { page: number; itemsPerPage: number }) => Promise<unknown>
): Promise<T[]> {
	const items: T[] = [];
	for (let page = 1; page <= MAX_PAGES; page += 1) {
		const result: HydraCollection<T> = collection<T>(await load({ page, itemsPerPage: PAGE_SIZE }));
		items.push(...result.member);
		if (result.member.length === 0 || items.length >= result.totalItems) break;
	}
	return distinct(items);
}
