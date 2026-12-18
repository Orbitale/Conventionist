/**
 * Situer un emplacement sur les plans affichés d'un évènement (FS PUB-06, BEN-04, PROP-09) : sur
 * lui-même, à défaut sur la salle ou l'étage qui le contient.
 */
import { api, NotFoundError } from '#lib/api/errors.ts';
import { listPublicEventLocations } from '#lib/api/generated/endpoints/schedule/schedule.ts';
import {
	getPublicEventMap,
	listPublicEventMaps
} from '#lib/api/generated/endpoints/venue/venue.ts';
import { collection } from '#lib/ui/list/hydra.ts';
import type { PublicEvent, PublicLocation, PublicMap } from './types.ts';

type MapPlaces = { id: string; elements: readonly { locationId: string }[] };
type Parents = readonly Pick<PublicLocation, 'id' | 'parentId'>[];

/** Premier plan où figure l'emplacement, ou un de ceux qui le contiennent. Fonction pure. */
export function findPlace<T extends MapPlaces>(
	maps: readonly T[],
	locations: Parents,
	locationId: string
): { map: T; locationId: string } | undefined {
	const seen = new Set<string>();
	for (let current: string | null | undefined = locationId; current && !seen.has(current);) {
		seen.add(current);
		const id: string = current;
		const map = maps.find(({ elements }) => elements.some((element) => element.locationId === id));
		if (map) return { map, locationId: id };
		current = locations.find((location) => location.id === id)?.parentId;
	}
	return undefined;
}

/** Page des plans, ouverte sur le bon plan et l'emplacement mis en évidence. */
export const planPath = (slug: string, mapId: string, locationId: string): string =>
	`/e/${slug}/maps?map=${mapId}&location=${locationId}`;

async function orEmpty<T>(work: Promise<unknown>): Promise<T[]> {
	try {
		return collection<T>(await work).member;
	} catch (error) {
		if (error instanceof NotFoundError) return [];
		throw error;
	}
}

export type EventPlaces = { maps: PublicMap[]; locations: PublicLocation[] };

/** Plans affichés, et arbre des emplacements s'il est public (programme publié, EVT-14). */
export async function loadPlaces(
	event: Pick<PublicEvent, 'slug' | 'schedulePublished'>
): Promise<EventPlaces> {
	const summaries = await orEmpty<Pick<PublicMap, 'id'>>(api(listPublicEventMaps(event.slug)));
	if (summaries.length === 0) return { maps: [], locations: [] };
	const [maps, locations] = await Promise.all([
		Promise.all(summaries.map(({ id }) => api(getPublicEventMap(event.slug, id)))),
		event.schedulePublished
			? orEmpty<PublicLocation>(api(listPublicEventLocations(event.slug)))
			: []
	]);
	return { maps, locations };
}
