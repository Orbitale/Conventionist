/**
 * The "Bénévolat" page of an event (V-13 dashboard, V-14 planning, assignment, attendance,
 * applications, CSV exports; docs/VOLUNTEERS.md C.4; contract docs/COMMANDS.md §12.7).
 */
import {
	VOLUNTEER_STATUSES,
	type Id,
	type Ref,
	type VolunteerFillStats,
	type VolunteerPostStats,
	type VolunteerShift,
	type VolunteerShiftDetail,
	type VolunteerStatus,
	type VolunteerTeamStats,
	type VolunteeringOverview
} from '#lib/types.ts';
import type { Args } from '../args.ts';
import type { CommandContext } from '../context.ts';
import type { SqlDriver } from '../driver.ts';
import { denyUnlessGranted, isAdmin, isGranted, requireUser } from '../permissions.ts';
import { dbToApiDateTime, parseJson, splitIds, toBool, toNullableString } from '../sql.ts';
import { BOOTH_LABEL_SQL } from './booths.ts';
import {
	ASSIGNMENT_COLUMNS,
	ASSIGNMENT_FROM,
	manageSubject,
	requireEvent,
	toAssignment,
	viewSubject,
	volunteerViewScope
} from './volunteer-common.ts';
import { eventShifts } from './volunteer-shifts.ts';
import { eventVolunteers } from './volunteers.ts';

const emptyStats = (): VolunteerFillStats => ({
	needed: 0,
	capacity: 0,
	confirmed: 0,
	waitlisted: 0,
	shifts_count: 0,
	understaffed_count: 0
});

/** BR-V-15: adds a shift to a team/post/event total. */
function addShift(stats: VolunteerFillStats, shift: VolunteerShift): void {
	stats.needed += shift.min_volunteers;
	stats.capacity += shift.capacity;
	stats.confirmed += shift.confirmed_count;
	stats.waitlisted += shift.waitlisted_count;
	stats.shifts_count += 1;
	if (shift.fill_status === 'understaffed') {
		stats.understaffed_count += 1;
	}
}

/**
 * Events whose volunteering the user can see (`volunteer.view`; admin: all), by `starts_at`
 * descending, then name, id.
 */
export async function listVolunteeringEvents(ctx: CommandContext, db: SqlDriver): Promise<Ref[]> {
	const user = requireUser(ctx);
	const scoped = !isAdmin(user);
	const rows = await db.query(
		`SELECT e.id, e.name FROM events e ${scoped ? `WHERE ${volunteerViewScope('e.id')}` : ''}
		ORDER BY e.starts_at DESC, e.name COLLATE NOCASE, e.id`,
		scoped ? [user.id, user.id] : []
	);
	return rows.map((row) => ({ id: String(row.id), name: String(row.name) }));
}

export async function getVolunteeringOverview(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteeringOverview> {
	const user = requireUser(ctx);
	const eventId = args.string('eventId');
	const event = await requireEvent(db, eventId);
	denyUnlessGranted(ctx, 'volunteer.view', await viewSubject(db, eventId));
	const canManage = isGranted(user, 'volunteering.manage', await manageSubject(db, eventId));

	const teamRows = await db.query(
		`SELECT vt.id, vt.name, vt.description, vt.color,
			(SELECT GROUP_CONCAT(l.user_id) FROM (SELECT user_id FROM volunteer_team_leads
				WHERE team_id = vt.id ORDER BY user_id) l) AS lead_ids
		FROM volunteer_teams vt WHERE vt.event_id = ? ORDER BY vt.name COLLATE NOCASE, vt.id`,
		[eventId]
	);
	const teams: VolunteerTeamStats[] = teamRows.map((row) => ({
		id: String(row.id),
		name: String(row.name),
		description: String(row.description ?? ''),
		color: toNullableString(row.color),
		lead_ids: splitIds(row.lead_ids),
		...emptyStats()
	}));
	const postRows = await db.query(
		`SELECT vp.id, vp.team_id, vp.name, vp.instructions, vp.required_skills, vp.booth_id,
			(SELECT ${BOOTH_LABEL_SQL} FROM booths b JOIN rooms r ON r.id = b.room_id
				JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id WHERE b.id = vp.booth_id)
				AS booth_label
		FROM volunteer_posts vp JOIN volunteer_teams vt ON vt.id = vp.team_id WHERE vt.event_id = ?
		ORDER BY vt.name COLLATE NOCASE, vt.id, vp.name COLLATE NOCASE, vp.id`,
		[eventId]
	);
	const posts: VolunteerPostStats[] = postRows.map((row) => ({
		id: String(row.id),
		team_id: String(row.team_id),
		name: String(row.name),
		instructions: String(row.instructions ?? ''),
		required_skills: parseJson<string[]>(row.required_skills, []),
		booth_id: toNullableString(row.booth_id),
		booth_label: toNullableString(row.booth_label),
		...emptyStats()
	}));

	const assignmentRows = await db.query(
		`SELECT ${ASSIGNMENT_COLUMNS} FROM ${ASSIGNMENT_FROM}
		JOIN volunteer_posts vp ON vp.id = vs.post_id JOIN volunteer_teams vt ON vt.id = vp.team_id
		WHERE vt.event_id = ?
		ORDER BY CASE a.status WHEN 'confirmed' THEN 0 ELSE 1 END, a.created_at, a.id`,
		[eventId]
	);
	const assignments = assignmentRows.map(toAssignment);
	const totals = { ...emptyStats(), planned_minutes: 0, worked_minutes: 0 };
	const shifts: VolunteerShiftDetail[] = (await eventShifts(db, eventId)).map((shift) => {
		const team = teams.find((t) => t.id === shift.team_id);
		const post = posts.find((p) => p.id === shift.post_id);
		for (const stats of [team, post, totals]) {
			if (stats) {
				addShift(stats, shift);
			}
		}
		return { ...shift, assignments: assignments.filter((a) => a.shift_id === shift.id) };
	});

	const volunteers = await eventVolunteers(db, eventId);
	const status_counts = Object.fromEntries(VOLUNTEER_STATUSES.map((s) => [s, 0])) as Record<
		VolunteerStatus,
		number
	>;
	for (const volunteer of volunteers) {
		status_counts[volunteer.status]++;
		totals.planned_minutes += volunteer.planned_minutes;
		totals.worked_minutes += volunteer.worked_minutes;
	}
	const managed_team_ids: Id[] = canManage
		? teams.map((team) => team.id)
		: teams.filter((team) => team.lead_ids.includes(user.id)).map((team) => team.id);

	return {
		event: {
			id: String(event.id),
			name: String(event.name),
			slug: String(event.slug),
			starts_at: dbToApiDateTime(event.starts_at),
			ends_at: dbToApiDateTime(event.ends_at),
			is_published: toBool(event.is_published),
			allow_volunteer_registration: toBool(event.allow_volunteer_registration)
		},
		can_manage: canManage,
		managed_team_ids,
		teams,
		posts,
		shifts,
		volunteers,
		status_counts,
		unassigned_volunteer_ids: volunteers
			.filter((v) => v.status === 'accepted' && v.confirmed_count === 0)
			.map((v) => v.id),
		totals
	};
}

export const volunteeringCommands = {
	list_volunteering_events: { access: 'user', handler: listVolunteeringEvents },
	get_volunteering_overview: { access: 'user', handler: getVolunteeringOverview }
} as const;
