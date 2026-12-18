import type { VolunteerLocationOptionJsonld } from '#lib/api/generated/model/index.ts';
import { fetchPostLocations, fetchPosts, fetchTeams } from './api.ts';
import type { Post, Team } from './types.ts';

/** Données de l'éditeur d'un poste, lisibles aussi d'un responsable d'équipe (BENO-01). */
export async function fetchPostEditor(
	eventId: string
): Promise<{ teams: Team[]; posts: Post[]; locations: VolunteerLocationOptionJsonld[] }> {
	const [teams, posts, locations] = await Promise.all([
		fetchTeams(eventId),
		fetchPosts(eventId),
		fetchPostLocations(eventId)
	]);
	return { teams, posts, locations };
}
