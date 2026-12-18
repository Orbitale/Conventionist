/** Lectures communes des écrans du bénévolat. Toutes les pages d'une liste sont lues (RT-08). */
import { api, NotFoundError, OfflineError } from '#lib/api/errors.ts';
import {
	getVolunteerShift,
	listAcceptedVolunteers,
	listMyVolunteerTeams,
	listShiftAssignments,
	listShiftWishes,
	listVolunteerLocations,
	listVolunteerPosts,
	listVolunteerSessions,
	listVolunteerShifts,
	listVolunteerTeams
} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
import type {
	ListShiftAssignmentsParams,
	ListShiftWishesParams,
	ListVolunteerShiftsParams,
	MyVolunteerTeamJsonld,
	VolunteerLocationOptionJsonld,
	VolunteerSessionOptionJsonld
} from '#lib/api/generated/model/index.ts';
import { fetchAll } from '#lib/events/api.ts';
import { collection } from '#lib/ui/list/hydra.ts';
import type { AcceptedPerson, Assignment, Post, Shift, Team, Wish } from './types.ts';

export const fetchTeams = async (eventId: string): Promise<Team[]> =>
	collection<Team>(await api(listVolunteerTeams(eventId))).member;

/** Équipes dont le compte est responsable, avec leur évènement (évènements archivés exclus). */
export const fetchMyTeams = () =>
	fetchAll<MyVolunteerTeamJsonld>((page) => api(listMyVolunteerTeams(page)));

export const fetchPosts = async (eventId: string): Promise<Post[]> =>
	collection<Post>(await api(listVolunteerPosts(eventId))).member;

export const fetchShifts = (eventId: string, params: ListVolunteerShiftsParams = {}) =>
	fetchAll<Shift>((page) => api(listVolunteerShifts(eventId, { ...params, ...page })));

/**
 * Un créneau de cet évènement ; `undefined` s'il n'existe pas ou n'est pas lisible. Hors ligne, il
 * se retrouve dans la liste gardée sur l'appareil.
 */
export async function fetchShift(eventId: string, shiftId: string): Promise<Shift | undefined> {
	try {
		return await api(getVolunteerShift(shiftId));
	} catch (error) {
		if (error instanceof NotFoundError) return undefined;
		if (!(error instanceof OfflineError)) throw error;
		return (await fetchShifts(eventId)).find(({ id }) => id === shiftId);
	}
}

/** Emplacements où situer un poste (BENO-R1) : gestionnaires et responsables d'équipe. */
export const fetchPostLocations = async (
	eventId: string
): Promise<VolunteerLocationOptionJsonld[]> =>
	collection<VolunteerLocationOptionJsonld>(await api(listVolunteerLocations(eventId))).member;

/** Séances planifiées auxquelles lier un créneau (BENO-03) : titre, horaire et emplacement. */
export const fetchLinkableSessions = (eventId: string) =>
	fetchAll<VolunteerSessionOptionJsonld>((page) => api(listVolunteerSessions(eventId, page)));

export const fetchAssignments = (eventId: string, params: ListShiftAssignmentsParams = {}) =>
	fetchAll<Assignment>((page) => api(listShiftAssignments(eventId, { ...params, ...page })));

export const fetchWishes = (eventId: string, params: ListShiftWishesParams = {}) =>
	fetchAll<Wish>((page) => api(listShiftWishes(eventId, { ...params, ...page })));

/** Bénévoles acceptés : disponibilités, souhaits et affectations, sans coordonnées. */
export const fetchAccepted = (eventId: string) =>
	fetchAll<AcceptedPerson>((page) => api(listAcceptedVolunteers(eventId, page)));

export type Organisation = { teams: Team[]; posts: Post[]; shifts: Shift[] };

/** Équipes, postes et créneaux que le compte peut lire (un responsable : ceux de ses équipes). */
export async function fetchOrganisation(eventId: string): Promise<Organisation> {
	const [teams, posts, shifts] = await Promise.all([
		fetchTeams(eventId),
		fetchPosts(eventId),
		fetchShifts(eventId)
	]);
	return { teams, posts, shifts };
}
