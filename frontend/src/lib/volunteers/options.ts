/** Options de listes déroulantes du bénévolat. Fonctions pures. */
import { timeRange } from '#lib/schedule/days.ts';
import { whenText } from './format.ts';
import type { Post, Shift, Team } from './types.ts';

export type Option = { value: string; label: string };

/** « Accueil — Entrée principale » : équipe puis poste, dans l'ordre des équipes. */
export function postOptions(posts: readonly Post[], teams: readonly Team[]): Option[] {
	return [...teams, undefined].flatMap((team) =>
		posts
			.filter((post) => (post.teamId ?? undefined) === team?.id)
			.map((post) => ({
				value: post.id,
				label: team ? `${team.name} — ${post.name}` : post.name
			}))
	);
}

type SessionLike = { id: string; title: string; startsAt: string; endsAt: string };

export const sessionOptions = (
	sessions: readonly SessionLike[],
	timeZone: string,
	locale: string
): Option[] =>
	sessions.map((session) => ({
		value: session.id,
		label: `${whenText(session, timeZone, locale)} · ${session.title}`
	}));

export const shiftOptions = (
	shifts: readonly Shift[],
	timeZone: string,
	locale: string,
	{ withPost = false, withDay = true }: { withPost?: boolean; withDay?: boolean } = {}
): Option[] =>
	shifts.map((shift) => ({
		value: shift.id,
		label: [
			withPost ? `${shift.postName} · ` : '',
			withDay ? whenText(shift, timeZone, locale) : timeRange(shift, timeZone),
			` (${shift.filled}/${shift.minVolunteers})`
		].join('')
	}));
