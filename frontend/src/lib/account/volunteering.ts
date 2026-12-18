/** Lecture d'une candidature bénévole (FS BEN-04). Fonctions pures. */
import type { MyAssignment, MyVolunteering } from './types.ts';

const ACTIVE = new Set(['assigned', 'present', 'done', 'absent']);

const byStart = (a: { startsAt: string }, b: { startsAt: string }) =>
	Date.parse(a.startsAt) - Date.parse(b.startsAt);

/** Affectations qui comptent encore (ni désistées ni retirées), dans l'ordre. */
export function activeAssignments({ assignments }: Pick<MyVolunteering, 'assignments'>) {
	return assignments.filter(({ status }) => ACTIVE.has(status)).sort(byStart);
}

export function nextAssignment(
	volunteering: Pick<MyVolunteering, 'assignments'>,
	now: Date
): MyAssignment | undefined {
	return activeAssignments(volunteering).find(
		({ status, endsAt }) => status === 'assigned' && Date.parse(endsAt) > now.getTime()
	);
}

/** La personne peut encore modifier sa candidature. */
export const isOpen = ({
	status,
	eventAvailable
}: Pick<MyVolunteering, 'status' | 'eventAvailable'>): boolean =>
	eventAvailable && (status === 'pending' || status === 'accepted');
