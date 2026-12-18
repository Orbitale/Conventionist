/**
 * Préchargement d'un évènement public pour le hors ligne (FS HL-05 a) : programme complet, fiches
 * des séances, emplacements et plans affichés avec leur image. Lancé par la mise en page
 * `/e/{slug}` ; plafonné par le socle (300 requêtes, 30 Mo).
 */
import { api } from '#lib/api/errors.ts';
import { getPublicEvent } from '#lib/api/generated/endpoints/event/event.ts';
import {
	getPublicSession,
	listPublicEventLocations,
	listPublicEventSessions
} from '#lib/api/generated/endpoints/schedule/schedule.ts';
import {
	getPublicEventMap,
	listPublicEventMaps
} from '#lib/api/generated/endpoints/venue/venue.ts';
import type { PreloadCall, PreloadList } from '#lib/offline/preload.svelte.ts';
import { collection } from '#lib/ui/list/hydra.ts';
import { loadPublicImage } from './public-file.ts';
import type { PublicMap, PublicSession } from './types.ts';

const publicEvent: PreloadList<{ slug: string }> = {
	id: 'public-event',
	audience: 'visitor',
	operations: [
		'getPublicEvent',
		'listPublicEventSessions',
		'listPublicEventLocations',
		'getPublicSession',
		'listPublicEventMaps',
		'getPublicEventMap',
		'getFile'
	],
	async plan({ slug }, fetchNow) {
		const event = await fetchNow({
			operationId: 'getPublicEvent',
			run: () => api(getPublicEvent(slug))
		});
		const calls: PreloadCall[] = [];
		const sessions: PublicSession[] = [];
		// Avant la publication du programme, seuls les plans se préchargent (PUB-02, EVT-14).
		if (event.schedulePublished) {
			calls.push({
				operationId: 'listPublicEventLocations',
				run: () => listPublicEventLocations(slug)
			});
		}
		for (const day of event.schedulePublished ? event.days : []) {
			const data = await fetchNow({
				operationId: 'listPublicEventSessions',
				run: () => api(listPublicEventSessions(slug, { day }))
			});
			sessions.push(...collection<PublicSession>(data).member);
		}
		const maps = await fetchNow({
			operationId: 'listPublicEventMaps',
			run: () => api(listPublicEventMaps(slug))
		});
		// Les plans d'abord : ils servent sur place ; les fiches ensuite, dans la limite du plafond.
		for (const map of collection<Pick<PublicMap, 'id' | 'imageId'>>(maps).member) {
			calls.push(
				{ operationId: 'getPublicEventMap', run: () => getPublicEventMap(slug, map.id) },
				{ operationId: 'getFile', run: () => loadPublicImage(map.imageId) }
			);
		}
		for (const { id } of sessions) {
			calls.push({ operationId: 'getPublicSession', run: () => getPublicSession(id) });
		}
		return calls;
	}
};

export default [publicEvent] satisfies PreloadList<{ slug: string }>[];
