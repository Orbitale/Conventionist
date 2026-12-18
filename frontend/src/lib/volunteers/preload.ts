/**
 * Préchargement du bénévolat pour le hors ligne (FS HL-05 c) : planning et affectations des
 * évènements gérés, et de ceux où le compte est responsable d'équipe, en cours ou à venir. Aucune coordonnée n'est lue.
 */
import { api } from '#lib/api/errors.ts';
import { listMyEvents } from '#lib/api/generated/endpoints/event/event.ts';
import {
	listMyVolunteerTeams,
	listShiftAssignments,
	listVolunteerPosts,
	listVolunteerShifts,
	listVolunteerTeams
} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
import type {
	EventSummaryForManagerJsonld,
	MyVolunteerTeamJsonld
} from '#lib/api/generated/model/index.ts';
import { PAGE_SIZE } from '#lib/events/api.ts';
import { upcoming } from '#lib/events/upcoming.ts';
import type { PreloadCall, PreloadList } from '#lib/offline/preload.svelte.ts';
import { collection } from '#lib/ui/list/hydra.ts';

/** Mêmes paramètres que les pages, pour lire la même entrée du cache. */
const FIRST_PAGE = { page: 1, itemsPerPage: PAGE_SIZE };

const planning: PreloadList = {
	id: 'manager-volunteers',
	audience: 'manager',
	operations: [
		'listMyEvents',
		'listMyVolunteerTeams',
		'listVolunteerTeams',
		'listVolunteerPosts',
		'listVolunteerShifts',
		'listShiftAssignments'
	],
	async plan(_params, fetchNow) {
		const data = await fetchNow({
			operationId: 'listMyEvents',
			run: () => api(listMyEvents({ itemsPerPage: PAGE_SIZE }))
		});
		const led = await fetchNow({
			operationId: 'listMyVolunteerTeams',
			run: () => api(listMyVolunteerTeams(FIRST_PAGE))
		});
		const ids = new Set(
			upcoming([
				...collection<EventSummaryForManagerJsonld>(data).member.filter(
					({ status }) => status !== 'archived'
				),
				...collection<MyVolunteerTeamJsonld>(led).member.map((team) => ({
					...team,
					id: team.eventId
				}))
			]).map(({ id }) => id)
		);
		return [...ids].flatMap((id): PreloadCall[] => [
			{ operationId: 'listVolunteerTeams', run: () => listVolunteerTeams(id) },
			{ operationId: 'listVolunteerPosts', run: () => listVolunteerPosts(id) },
			{ operationId: 'listVolunteerShifts', run: () => listVolunteerShifts(id, FIRST_PAGE) },
			{ operationId: 'listShiftAssignments', run: () => listShiftAssignments(id, FIRST_PAGE) }
		]);
	}
};

export default [planning] satisfies PreloadList[];
