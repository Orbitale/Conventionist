/** Décompte des inscrits d'une séance (FS PROP-10). Fonctions pures. */
import type { Attendee } from '#lib/account/types.ts';

/** Attendu : confirmé, ou en cours de confirmation (sa place est retenue). */
export const isExpected = ({ status }: Pick<Attendee, 'status'>): boolean =>
	status === 'confirmed' || status === 'pending';

export function attendanceTotals(
	attendees: readonly Pick<Attendee, 'status' | 'partySize' | 'attended'>[]
): { registrations: number; people: number; present: number } {
	const expected = attendees.filter(isExpected);
	const people = (list: readonly Pick<Attendee, 'partySize'>[]) =>
		list.reduce((total, { partySize }) => total + partySize, 0);
	return {
		registrations: expected.length,
		people: people(expected),
		present: people(expected.filter(({ attended }) => attended))
	};
}

/** Pointage d'un bénévole par l'animateur : à ± 2 h autour du créneau (PROP-11). */
export function inCheckWindow(period: { startsAt: string; endsAt: string }, now: Date): boolean {
	const margin = 2 * 60 * 60 * 1000;
	return (
		now.getTime() >= Date.parse(period.startsAt) - margin &&
		now.getTime() <= Date.parse(period.endsAt) + margin
	);
}
