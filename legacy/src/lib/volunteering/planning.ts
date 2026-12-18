import type {
	Volunteer,
	VolunteerFillStats,
	VolunteerFillStatus,
	VolunteerShiftDetail,
	VolunteeringOverview
} from '#lib/types.ts';

/**
 * Pure helpers of the "Bénévolat" pages (docs/VOLUNTEERS.md C.4): hours, fill rates, calendar
 * rows/events of the planning (V-14) and the volunteers that can be assigned to a shift (V-09).
 * The backend stays the judge (COMMANDS.md §12): these flags only order and label the choices.
 */

/** `125` → `2 h 05` (BR-V-14 hours, whole minutes). */
export function formatMinutes(minutes: number): string {
	const safe = Number.isFinite(minutes) && minutes > 0 ? Math.floor(minutes) : 0;
	return `${Math.floor(safe / 60)} h ${String(safe % 60).padStart(2, '0')}`;
}

/**
 * Fill rate of a team / post / event in percent (BR-V-15): confirmed places over the needed ones
 * (Σ min), capped at 100; 100 when nothing is needed.
 */
export function fillRate(stats: Pick<VolunteerFillStats, 'needed' | 'confirmed'>): number {
	if (stats.needed <= 0) {
		return 100;
	}
	return Math.min(100, Math.round((stats.confirmed / stats.needed) * 100));
}

/** Bootstrap colour of a fill status. */
export const FILL_COLORS: Record<VolunteerFillStatus, string> = {
	understaffed: 'danger',
	ok: 'success',
	full: 'primary'
};

/** Hex colours of the planning events (Bootstrap's danger, success and primary). */
const FILL_HEX: Record<VolunteerFillStatus, string> = {
	understaffed: '#dc3545',
	ok: '#198754',
	full: '#0d6efd'
};

/** One planning row per post, grouped under its team (V-14). */
export interface PlanningResource {
	id: string;
	title: string;
	children?: PlanningResource[];
	extendedProps: { kind: 'team' | 'post' };
}

export function planningResources(overview: VolunteeringOverview): PlanningResource[] {
	return overview.teams
		.map((team) => ({
			id: `team:${team.id}`,
			title: team.name,
			extendedProps: { kind: 'team' as const },
			children: overview.posts
				.filter((post) => post.team_id === team.id)
				.map((post) => ({
					id: post.id,
					title: post.name,
					extendedProps: { kind: 'post' as const }
				}))
		}))
		.filter((team) => team.children.length > 0);
}

/** Text of a shift box: `2/3` (+ waiting list). */
export function shiftFillText(
	shift: Pick<VolunteerShiftDetail, 'confirmed_count' | 'capacity' | 'waitlisted_count'>
): string {
	const base = `${shift.confirmed_count}/${shift.capacity}`;
	return shift.waitlisted_count > 0 ? `${base} (+${shift.waitlisted_count})` : base;
}

/** Shifts → calendar events, coloured by fill status (BR-V-15). */
export function planningEvents(overview: VolunteeringOverview) {
	return overview.shifts.map((shift) => ({
		id: shift.id,
		resourceIds: [shift.post_id],
		title: `${shift.post_name} · ${shiftFillText(shift)}`,
		start: shift.starts_at,
		end: shift.ends_at,
		color: FILL_HEX[shift.fill_status],
		extendedProps: { fill_status: shift.fill_status }
	}));
}

/** Calendar range of the planning: the event and every shift (set-up the day before...). */
export function planningRange(overview: VolunteeringOverview): { first: string; last: string } {
	const dates = [
		overview.event.starts_at,
		overview.event.ends_at,
		...overview.shifts.flatMap((shift) => [shift.starts_at, shift.ends_at])
	].map((value) => value.slice(0, 10));
	dates.sort();
	return { first: dates[0], last: dates[dates.length - 1] };
}

const overlaps = (
	a: { starts_at: string; ends_at: string },
	b: { starts_at: string; ends_at: string }
) => a.starts_at < b.ends_at && a.ends_at > b.starts_at;

/** A volunteer that could be assigned to a shift, with what the backend would object to. */
export interface AssignmentCandidate {
	volunteer: Volunteer;
	/** Confirmed elsewhere at the same time (BR-V-09 rule 4: refused). */
	overlap: boolean;
	/** Outside the declared availabilities (rule 6: needs `force`). */
	unavailable: boolean;
	/** The shift's team is one of the volunteer's preferred teams. */
	preferred: boolean;
}

/**
 * Accepted volunteers not already on the shift (rules 2 and 3), preferred team first, then the
 * ones without overlap, then by name.
 */
export function assignmentCandidates(
	overview: VolunteeringOverview,
	shift: VolunteerShiftDetail
): AssignmentCandidate[] {
	const onShift = new Set(shift.assignments.map((a) => a.volunteer_id));
	const confirmedShifts = new Map<string, VolunteerShiftDetail[]>();
	for (const other of overview.shifts) {
		if (other.id === shift.id) {
			continue;
		}
		for (const assignment of other.assignments) {
			if (assignment.status === 'confirmed') {
				const list = confirmedShifts.get(assignment.volunteer_id) ?? [];
				list.push(other);
				confirmedShifts.set(assignment.volunteer_id, list);
			}
		}
	}
	return overview.volunteers
		.filter((volunteer) => volunteer.status === 'accepted' && !onShift.has(volunteer.id))
		.map((volunteer) => ({
			volunteer,
			overlap: (confirmedShifts.get(volunteer.id) ?? []).some((other) => overlaps(other, shift)),
			unavailable:
				volunteer.availabilities.length > 0 &&
				!volunteer.availabilities.some(
					(a) => a.starts_at <= shift.starts_at && a.ends_at >= shift.ends_at
				),
			preferred: volunteer.team_ids.includes(shift.team_id)
		}))
		.sort(
			(a, b) =>
				Number(b.preferred) - Number(a.preferred) ||
				Number(a.overlap) - Number(b.overlap) ||
				Number(a.unavailable) - Number(b.unavailable) ||
				a.volunteer.name.localeCompare(b.volunteer.name)
		);
}
