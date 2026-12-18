/** Actions partagées par la page d'un créneau, le jour J et la fiche d'une personne. */
import { api } from '#lib/api/errors.ts';
import {
	assignVolunteer,
	checkInShiftAssignment,
	checkOutShiftAssignment,
	markShiftAssignmentAbsent,
	removeShiftAssignment,
	resetShiftAssignmentAttendance
} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
import { translate } from '#lib/i18n/index.ts';
import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
import { conflictCode, volunteerErrors } from './errors.ts';
import type { Assignment } from './types.ts';

export type Attendance = 'checkIn' | 'checkOut' | 'absent' | 'reset';

const CALLS: Record<Attendance, (id: string) => Promise<unknown>> = {
	checkIn: (id) => api(checkInShiftAssignment(id, {})),
	checkOut: (id) => api(checkOutShiftAssignment(id, {})),
	absent: (id) => api(markShiftAssignmentAbsent(id)),
	reset: (id) => api(resetShiftAssignmentAttendance(id))
};

/** Actions de pointage permises par le statut (l'API refuse les autres). */
export function attendanceFor(status: string): Attendance[] {
	if (status === 'assigned') return ['checkIn', 'absent'];
	if (status === 'present') return ['checkOut', 'reset'];
	return status === 'done' || status === 'absent' ? ['reset'] : [];
}

/** Rend vrai si l'action a réussi. */
export async function markAttendance(assignment: Assignment, action: Attendance): Promise<boolean> {
	try {
		await CALLS[action](assignment.id);
		notifySuccess(
			translate(`volunteers.attendance.${action}Done`, { name: assignment.volunteerName })
		);
		return true;
	} catch (error) {
		volunteerErrors.notify(error);
		return false;
	}
}

export async function removeAssignment(assignment: {
	id: string;
	version: number;
	volunteerName: string;
	postName: string;
}): Promise<boolean> {
	const { volunteerName: name, postName: post } = assignment;
	const confirmed = await confirm({
		title: translate('volunteers.assign.removeTitle', { name }),
		message: translate('volunteers.assign.removeText', { name, post }),
		danger: true,
		confirmLabel: translate('volunteers.assign.remove')
	});
	if (!confirmed) return false;
	try {
		await api(removeShiftAssignment(assignment.id, { version: assignment.version }));
		notifySuccess(translate('volunteers.assign.removed', { name }));
		return true;
	} catch (error) {
		volunteerErrors.notify(error);
		return false;
	}
}

/**
 * Affecte une personne. Hors de ses disponibilités (`outside`, ou refus de l'API), on demande de
 * confirmer avant de forcer (FS BENO-07) ; les autres refus sont expliqués.
 */
export async function assignPerson(
	shift: { id: string; postName: string },
	person: { id: string; name: string },
	outside: boolean
): Promise<boolean> {
	const values = { name: person.name, post: shift.postName };
	const askToForce = () =>
		confirm({
			title: translate('volunteers.assign.forceTitle', values),
			message: translate('volunteers.assign.forceText', values),
			confirmLabel: translate('volunteers.assign.force')
		});
	const send = (forceAvailability: boolean) =>
		api(assignVolunteer(shift.id, { volunteerId: person.id, forceAvailability }));

	if (outside && !(await askToForce())) return false;
	try {
		try {
			await send(outside);
		} catch (error) {
			if (outside || conflictCode(error) !== 'outside_availability') throw error;
			if (!(await askToForce())) return false;
			await send(true);
		}
		notifySuccess(translate('volunteers.assign.done', values));
		return true;
	} catch (error) {
		volunteerErrors.notify(error);
		return false;
	}
}
