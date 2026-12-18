import type { Post } from './types.ts';

export type PostPlace = 'none' | 'location' | 'free';

/**
 * Valeurs de départ du formulaire d'un poste. Un NOUVEAU poste est interne : seul un choix explicite
 * le propose au public (FS BENO-R4, DEC-26).
 */
export function postValues(post: Post | undefined, teamId = '') {
	const place: PostPlace = post?.locationId ? 'location' : post?.freeLocation ? 'free' : 'none';
	return {
		name: post?.name ?? '',
		teamId: post ? (post.teamId ?? '') : teamId,
		place,
		locationId: post?.locationId ?? '',
		freeLocation: post?.freeLocation ?? '',
		public: post?.public ?? false,
		publicDescription: post?.publicDescription ?? '',
		desiredSkills: post?.desiredSkills ?? '',
		instructions: post?.instructions ?? ''
	};
}
