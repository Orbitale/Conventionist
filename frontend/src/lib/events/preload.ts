/**
 * Préchargement des évènements gérés pour le hors ligne (FS HL-05 b et c) : évènement, tableau de
 * bord, emplacements, programme et séances jour par jour, puis inscrits par séance. Les paramètres
 * sont ceux des pages, pour lire les mêmes entrées du cache. Le serveur interdit la mise en cache
 * des inscrits (coordonnées) dans un navigateur : cette partie ne sert que dans l'application.
 */
import { api } from '#lib/api/errors.ts';
import {
	getEvent,
	getEventContext,
	getEventDashboard,
	getEventPublicationChecklist,
	listEventAlerts,
	listMyEvents
} from '#lib/api/generated/endpoints/event/event.ts';
import { listEventRegistrations } from '#lib/api/generated/endpoints/registration/registration.ts';
import {
	getSession,
	listEventSessions,
	listEventTimeSlots
} from '#lib/api/generated/endpoints/schedule/schedule.ts';
import { listVenueLocations } from '#lib/api/generated/endpoints/venue/venue.ts';
import type {
	EventSummaryForManagerJsonld,
	SessionForManagerJsonld
} from '#lib/api/generated/model/index.ts';
import type { PreloadCall, PreloadList } from '#lib/offline/preload.svelte.ts';
import { eventDays } from '#lib/schedule/days.ts';
import { collection } from '#lib/ui/list/hydra.ts';
import { PAGE_SIZE } from './api.ts';
import { upcoming } from './upcoming.ts';

/**
 * Lectures au plus pour cette liste. Aucun plafond d'évènements (HL-05 : « chaque évènement ») : seul
 * le détail des séances est borné, pour laisser au bénévolat sa part des 300 requêtes communes.
 */
const MAX_CALLS = 200;
const FIRST_PAGE = { page: 1, itemsPerPage: PAGE_SIZE };

const managedEvents: PreloadList = {
	id: 'manager-events',
	audience: 'manager',
	operations: [
		'listMyEvents',
		'getEventContext',
		'getEvent',
		'getEventDashboard',
		'listEventAlerts',
		'getEventPublicationChecklist',
		'listVenueLocations',
		'listEventTimeSlots',
		'listEventSessions',
		'getSession',
		'listEventRegistrations'
	],
	async plan(_params, fetchNow) {
		const mine = await fetchNow({
			operationId: 'listMyEvents',
			run: () => api(listMyEvents({ itemsPerPage: PAGE_SIZE }))
		});
		const events = upcoming(
			collection<EventSummaryForManagerJsonld>(mine).member.filter(
				({ status }) => status !== 'archived'
			)
		);

		const calls: PreloadCall[] = [];
		const attendees: PreloadCall[] = [];
		// Un évènement après l'autre, le plus proche d'abord : les lectures s'étalent, et si le plafond
		// commun coupe, c'est le plus lointain qui manque.
		const planEvent = async (id: string) => {
			const event = await fetchNow({ operationId: 'getEvent', run: () => api(getEvent(id)) });
			calls.push(
				{ operationId: 'getEventContext', run: () => getEventContext(id) },
				{ operationId: 'getEventDashboard', run: () => getEventDashboard(id) },
				{ operationId: 'listEventAlerts', run: () => listEventAlerts(id) },
				{
					operationId: 'getEventPublicationChecklist',
					run: () => getEventPublicationChecklist(id)
				},
				{ operationId: 'listVenueLocations', run: () => listVenueLocations(event.venueId) }
			);
			for (const day of eventDays(event, event.timezone)) {
				calls.push({
					operationId: 'listEventTimeSlots',
					run: () => listEventTimeSlots(id, { day })
				});
				const data = await fetchNow({
					operationId: 'listEventSessions',
					run: () => api(listEventSessions(id, { ...FIRST_PAGE, status: 'planned', day }))
				});
				for (const session of collection<SessionForManagerJsonld>(data).member) {
					attendees.push({ operationId: 'getSession', run: () => getSession(session.id) });
					if (session.access !== 'registration') continue;
					attendees.push({
						operationId: 'listEventRegistrations',
						run: () => listEventRegistrations(id, { ...FIRST_PAGE, sessionId: session.id })
					});
				}
			}
		};
		// Une lecture refusée (évènement illisible, plafond atteint) ne perd pas ce qui est déjà prévu.
		for (const { id } of events) await planEvent(id).catch(() => undefined);
		// Le programme de tous les évènements d'abord ; le détail des séances dans la limite du plafond.
		return [...calls, ...attendees.slice(0, Math.max(0, MAX_CALLS - calls.length))];
	}
};

export default [managedEvents] satisfies PreloadList[];
