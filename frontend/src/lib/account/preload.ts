/**
 * Préchargement de « Mon espace » pour le hors ligne (FS HL-05 b) : mon programme, mes
 * inscriptions, mon bénévolat, mes activités et séances ; puis, pour chaque évènement non terminé
 * où j'ai un engagement, son programme jour par jour et ses plans affichés avec leur image.
 */
import { api } from '#lib/api/errors.ts';
import { getActivity, listMyActivities } from '#lib/api/generated/endpoints/activity/activity.ts';
import { getPublicEvent, listPublicEvents } from '#lib/api/generated/endpoints/event/event.ts';
import { listMyInvitations } from '#lib/api/generated/endpoints/my-invitation/my-invitation.ts';
import { getMyProposal, listMyProposals } from '#lib/api/generated/endpoints/proposal/proposal.ts';
import {
	getMyRegistration,
	listMyRegistrations,
	listSessionAttendees
} from '#lib/api/generated/endpoints/registration/registration.ts';
import {
	getPublicSession,
	getSessionForHost,
	listMySchedule,
	listMySessions,
	listPublicEventLocations,
	listPublicEventSessions
} from '#lib/api/generated/endpoints/schedule/schedule.ts';
import {
	getPublicEventMap,
	listPublicEventMaps
} from '#lib/api/generated/endpoints/venue/venue.ts';
import {
	getMyVolunteering,
	listMyVolunteering,
	listSessionVolunteers
} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
import type { PreloadCall, PreloadList } from '#lib/offline/preload.svelte.ts';
import { loadPublicImage } from '#lib/site/public-file.ts';
import type { PublicMap } from '#lib/site/types.ts';
import { collection } from '#lib/ui/list/hydra.ts';
import { PAGE_SIZE } from './pages.ts';
import type {
	HostedSession,
	MyActivity,
	MyProposal,
	MyRegistration,
	MyVolunteering,
	PublicEventSummary,
	ScheduleItem
} from './types.ts';

// Mêmes paramètres que les pages : l'entrée de cache est l'URL exacte.
const first = { page: 1, itemsPerPage: PAGE_SIZE };

const account: PreloadList = {
	id: 'account',
	audience: 'account',
	operations: [
		'listMySchedule',
		'listMyInvitations',
		'listMyRegistrations',
		'getMyRegistration',
		'listMyVolunteering',
		'getMyVolunteering',
		'listMyActivities',
		'getActivity',
		'listMyProposals',
		'getMyProposal',
		'listMySessions',
		'getSessionForHost',
		'listSessionAttendees',
		'listSessionVolunteers',
		'listPublicEvents',
		'getPublicEvent',
		'listPublicEventLocations',
		'listPublicEventSessions',
		'getPublicSession',
		'listPublicEventMaps',
		'getPublicEventMap',
		'getFile'
	],
	async plan(_params, fetchNow) {
		const list = async <T>(operationId: string, run: () => Promise<unknown>): Promise<T[]> => {
			try {
				return collection<T>(await fetchNow({ operationId, run })).member;
			} catch {
				return [];
			}
		};

		const schedule = await list<ScheduleItem>('listMySchedule', () => api(listMySchedule(first)));
		const registrations = await list<MyRegistration>('listMyRegistrations', () =>
			api(listMyRegistrations({ ...first, period: 'upcoming' }))
		);
		const volunteering = await list<MyVolunteering>('listMyVolunteering', () =>
			api(listMyVolunteering(first))
		);
		const activities = await list<MyActivity>('listMyActivities', () =>
			api(listMyActivities(first))
		);
		const proposals = await list<MyProposal>('listMyProposals', () => api(listMyProposals(first)));
		const sessions = await list<HostedSession>('listMySessions', () => api(listMySessions(first)));

		const now = Date.now();
		const calls: PreloadCall[] = [
			{ operationId: 'listMyInvitations', run: () => listMyInvitations() },
			{
				operationId: 'listMyRegistrations',
				run: () => listMyRegistrations({ ...first, period: 'past' })
			},
			...registrations.map(({ id }) => ({
				operationId: 'getMyRegistration',
				run: () => getMyRegistration(id)
			})),
			...registrations.map(({ sessionId }) => ({
				operationId: 'getPublicSession',
				run: () => getPublicSession(sessionId)
			})),
			...volunteering.map(({ id }) => ({
				operationId: 'getMyVolunteering',
				run: () => getMyVolunteering(id)
			})),
			...activities.map(({ id }) => ({ operationId: 'getActivity', run: () => getActivity(id) })),
			...proposals.map(({ id }) => ({
				operationId: 'getMyProposal',
				run: () => getMyProposal(id)
			}))
		];
		for (const { id } of sessions.filter(({ endsAt }) => Date.parse(endsAt) > now)) {
			calls.push(
				{ operationId: 'getSessionForHost', run: () => getSessionForHost(id) },
				{ operationId: 'listSessionAttendees', run: () => listSessionAttendees(id, first) },
				{ operationId: 'listSessionVolunteers', run: () => listSessionVolunteers(id) }
			);
		}

		const mine = new Set([
			...schedule.map(({ eventId }) => eventId),
			...registrations.map(({ eventId }) => eventId),
			...volunteering.map(({ eventId }) => eventId),
			...sessions.map(({ eventId }) => eventId)
		]);
		if (mine.size === 0) return calls;

		const events = await list<PublicEventSummary>('listPublicEvents', () =>
			api(listPublicEvents({ ...first, period: 'upcoming' }))
		);
		for (const { slug } of events.filter(({ id }) => mine.has(id))) {
			try {
				const event = await fetchNow({
					operationId: 'getPublicEvent',
					run: () => api(getPublicEvent(slug))
				});
				// Avant la publication du programme, seuls les plans se préchargent (PUB-02, EVT-14).
				if (event.schedulePublished) {
					calls.push({
						operationId: 'listPublicEventLocations',
						run: () => listPublicEventLocations(slug)
					});
				}
				for (const day of event.schedulePublished ? event.days : []) {
					calls.push({
						operationId: 'listPublicEventSessions',
						run: () => listPublicEventSessions(slug, { day })
					});
				}
				const maps = await list<Pick<PublicMap, 'id' | 'imageId'>>('listPublicEventMaps', () =>
					api(listPublicEventMaps(slug))
				);
				for (const map of maps) {
					calls.push(
						{ operationId: 'getPublicEventMap', run: () => getPublicEventMap(slug, map.id) },
						{ operationId: 'getFile', run: () => loadPublicImage(map.imageId) }
					);
				}
			} catch {
				// Évènement dépublié entre-temps, ou plafond atteint : les autres lectures continuent.
			}
		}
		return calls;
	}
};

export default [account] satisfies PreloadList[];
