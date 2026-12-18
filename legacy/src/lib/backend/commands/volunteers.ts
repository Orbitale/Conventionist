/**
 * Volunteers / applications entered or managed by the organisers (V-07, V-08, V-17,
 * docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.5). Seeing them needs `volunteer.view`
 * (event creators + every team lead of the event); creating, editing, deleting them and changing
 * their status `volunteering.manage` (event creators).
 */
import {
	VOLUNTEER_STATUSES,
	type Id,
	type Paginated,
	type Violation,
	type Volunteer,
	type VolunteerSort,
	type VolunteerStatus
} from '#lib/types.ts';
import type { Args } from '../args.ts';
import { paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, requireUser } from '../permissions.ts';
import { formatDbDateTime, newId } from '../sql.ts';
import {
	collectViolations,
	nullableText,
	optionalId,
	requiredId,
	requiredText,
	validateEmail
} from '../validation.ts';
import {
	applyViewScope,
	availabilities,
	changeVolunteerStatus,
	checkEventTeams,
	freeText,
	loadVolunteerExtras,
	manageSubject,
	releaseAssignments,
	stringSet,
	toVolunteerBase,
	viewSubject,
	VOLUNTEER_COLUMNS,
	VOLUNTEER_FROM,
	writeVolunteerLists,
	type DbAvailability
} from './volunteer-common.ts';

const VOLUNTEER_SORTS: Record<VolunteerSort, string> = {
	name: 'vo.name COLLATE NOCASE',
	status: 'vo.status',
	created_at: 'vo.created_at'
};

/** Volunteer rows → `Volunteer`s (teams, availabilities, figures: one query each). */
export async function toVolunteers(db: SqlDriver, rows: Row[]): Promise<Volunteer[]> {
	const extras = await loadVolunteerExtras(
		db,
		rows.map((row) => String(row.id))
	);
	return rows.map((row) => {
		const base = toVolunteerBase(row);
		const teams = extras.teams.get(base.id) ?? [];
		const figures = extras.figures.get(base.id);
		return {
			...base,
			event_name: String(row.event_name),
			username: row.username === null || row.username === undefined ? null : String(row.username),
			notes: String(row.notes ?? ''),
			team_ids: teams.map((team) => team.id),
			teams,
			availabilities: extras.availabilities.get(base.id) ?? [],
			confirmed_count: figures?.confirmed ?? 0,
			waitlisted_count: figures?.waitlisted ?? 0,
			planned_minutes: figures?.planned_minutes ?? 0,
			worked_minutes: figures?.worked_minutes ?? 0
		};
	});
}

export async function findVolunteer(db: SqlDriver, id: Id): Promise<Volunteer> {
	const row = await db.get(`SELECT ${VOLUNTEER_COLUMNS} FROM ${VOLUNTEER_FROM} WHERE vo.id = ?`, [
		id
	]);
	if (!row) {
		throw notFound();
	}
	return (await toVolunteers(db, [row]))[0];
}

/** Every application of an event, by name (overview, CSV exports). */
export async function eventVolunteers(db: SqlDriver, eventId: Id): Promise<Volunteer[]> {
	const rows = await db.query(
		`SELECT ${VOLUNTEER_COLUMNS} FROM ${VOLUNTEER_FROM} WHERE vo.event_id = ?
		ORDER BY vo.name COLLATE NOCASE, vo.id`,
		[eventId]
	);
	return toVolunteers(db, rows);
}

export async function listVolunteers(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<Volunteer>> {
	requireUser(ctx);
	const list = readListParams(args, Object.keys(VOLUNTEER_SORTS) as VolunteerSort[], {
		sort: 'name',
		direction: 'asc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	applyViewScope(ctx, 'vo.event_id', where, params);
	const eventId = optionalId(args, 'eventId');
	if (eventId) {
		where.push('vo.event_id = ?');
		params.push(eventId);
	}
	const status = args.value('status');
	if (status !== undefined && status !== null && status !== '') {
		where.push('vo.status = ?');
		params.push(args.oneOf('status', VOLUNTEER_STATUSES));
	}
	const teamId = optionalId(args, 'teamId');
	if (teamId) {
		where.push(
			'EXISTS (SELECT 1 FROM volunteer_team_preferences tp WHERE tp.volunteer_id = vo.id AND tp.team_id = ?)'
		);
		params.push(teamId);
	}
	const page = await paginate(
		db,
		list,
		{
			select: VOLUNTEER_COLUMNS,
			from: VOLUNTEER_FROM,
			where,
			params,
			sorts: VOLUNTEER_SORTS,
			tieBreaker: 'vo.id',
			searchColumns: ['vo.name', 'vo.email', 'vo.phone', 'vo.skills']
		},
		(row) => row
	);
	return { ...page, items: await toVolunteers(db, page.items) };
}

export async function getVolunteer(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Volunteer> {
	requireUser(ctx);
	const volunteer = await findVolunteer(db, args.string('volunteerId'));
	denyUnlessGranted(ctx, 'volunteer.view', await viewSubject(db, volunteer.event_id));
	return volunteer;
}

interface VolunteerData {
	event_id: string;
	name: string;
	email: string | null;
	phone: string | null;
	skills: string[];
	team_ids: string[];
	availabilities: DbAvailability[];
	message: string;
	notes: string;
	/** `null` = unchanged (update without `status`). */
	status: VolunteerStatus | null;
}

/**
 * Payload of create/update. `status` must be one of the statuses (`invalid_params` otherwise).
 * Violations, in this order: `name`, `event_id` (required; unknown → `validators.not_found`;
 * update: another event → `validators.cannot_change`), `email` (`too_long`, `email_invalid`),
 * `phone` (`too_long`), `skills` (BR-V-04), `team_ids` (BR-V-04, teams of the event), then
 * `availabilities` (BR-V-05). On create, an existing event the user cannot manage → `forbidden`.
 */
async function readVolunteerPayload(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args,
	current: Volunteer | null
): Promise<VolunteerData> {
	const payload = args.object('payload');
	const status = payload.has('status')
		? payload.oneOf('status', VOLUNTEER_STATUSES)
		: current
			? null
			: 'accepted';
	const violations: Violation[] = [];
	const name = requiredText(payload, 'name', violations);
	const event_id = requiredId(payload, 'event_id', violations);
	let eventOk = false;
	if (event_id && current && event_id !== current.event_id) {
		violations.push({ field: 'event_id', message: 'validators.cannot_change' });
	} else if (event_id && current) {
		eventOk = true;
	} else if (event_id) {
		if (await db.get('SELECT id FROM events WHERE id = ?', [event_id])) {
			denyUnlessGranted(ctx, 'volunteering.manage', await manageSubject(db, event_id));
			eventOk = true;
		} else {
			violations.push({ field: 'event_id', message: 'validators.not_found' });
		}
	}
	const email = nullableText(payload, 'email', violations);
	validateEmail('email', email, violations);
	const phone = nullableText(payload, 'phone', violations);
	const skills = stringSet(payload, 'skills', violations, true);
	const team_ids = stringSet(payload, 'team_ids', violations, false);
	await checkEventTeams(db, eventOk ? event_id : null, team_ids, 'team_ids', violations);
	const periods = availabilities(payload, 'availabilities', violations);
	collectViolations(violations);
	return {
		event_id,
		name,
		email,
		phone,
		skills,
		team_ids,
		availabilities: periods,
		message: freeText(payload, 'message'),
		notes: freeText(payload, 'notes'),
		status
	};
}

/**
 * V-07 / BR-V-08: an organiser enters a volunteer (no account needed). When the e-mail matches
 * (case-insensitively) an account that has no application on this event yet, the volunteer is
 * attached to that account.
 */
export async function createVolunteer(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Volunteer> {
	requireUser(ctx);
	const data = await readVolunteerPayload(ctx, db, args, null);
	const id = newId();
	const now = formatDbDateTime(ctx.now());
	await db.transaction(async (tx) => {
		let userId: string | null = null;
		if (data.email) {
			const account = await tx.get(
				`SELECT u.id FROM users u WHERE u.email = ? COLLATE NOCASE
				AND NOT EXISTS (SELECT 1 FROM volunteers x WHERE x.event_id = ? AND x.user_id = u.id)
				ORDER BY u.id LIMIT 1`,
				[data.email, data.event_id]
			);
			userId = account ? String(account.id) : null;
		}
		await tx.run(
			`INSERT INTO volunteers (id, event_id, user_id, name, email, phone, skills, message, notes,
				status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
			[
				id,
				data.event_id,
				userId,
				data.name,
				data.email,
				data.phone,
				JSON.stringify(data.skills),
				data.message,
				data.notes,
				data.status ?? 'accepted',
				now,
				now
			]
		);
		await writeVolunteerLists(tx, id, data.team_ids, data.availabilities, newId);
	});
	return findVolunteer(db, id);
}

/** PUT semantics; `user_id` never changes; a new `status` applies BR-V-13. */
export async function updateVolunteer(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Volunteer> {
	requireUser(ctx);
	const volunteer = await findVolunteer(db, args.string('volunteerId'));
	denyUnlessGranted(ctx, 'volunteering.manage', await manageSubject(db, volunteer.event_id));
	const data = await readVolunteerPayload(ctx, db, args, volunteer);
	await db.transaction(async (tx) => {
		await tx.run(
			`UPDATE volunteers SET name = ?, email = ?, phone = ?, skills = ?, message = ?, notes = ?,
				updated_at = ? WHERE id = ?`,
			[
				data.name,
				data.email,
				data.phone,
				JSON.stringify(data.skills),
				data.message,
				data.notes,
				formatDbDateTime(ctx.now()),
				volunteer.id
			]
		);
		await writeVolunteerLists(tx, volunteer.id, data.team_ids, data.availabilities, newId);
		if (data.status !== null && data.status !== volunteer.status) {
			await changeVolunteerStatus(tx, volunteer.id, data.status, ctx.now());
		}
	});
	return findVolunteer(db, volunteer.id);
}

/** V-08 / BR-V-13: accept, reject, put back to pending, mark withdrawn. */
export async function setVolunteerStatus(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Volunteer> {
	requireUser(ctx);
	const volunteerId = args.string('volunteerId');
	const status = args.oneOf('status', VOLUNTEER_STATUSES);
	const volunteer = await findVolunteer(db, volunteerId);
	denyUnlessGranted(ctx, 'volunteering.manage', await manageSubject(db, volunteer.event_id));
	if (status !== volunteer.status) {
		await db.transaction((tx) => changeVolunteerStatus(tx, volunteer.id, status, ctx.now()));
	}
	return findVolunteer(db, volunteer.id);
}

/**
 * BR-V-16: deleted with its assignments, availabilities and preferences, unless one of its
 * assignments is checked in (`blocking: [{ kind: 'volunteer_assignment', count }]`). Freed
 * confirmed places promote the waiting lists (BR-V-11).
 */
export async function deleteVolunteer(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	requireUser(ctx);
	const volunteer = await findVolunteer(db, args.string('volunteerId'));
	denyUnlessGranted(ctx, 'volunteering.manage', await manageSubject(db, volunteer.event_id));
	const checkedIn = await db.get<{ n: number }>(
		'SELECT COUNT(*) AS n FROM volunteer_assignments WHERE volunteer_id = ? AND checked_in_at IS NOT NULL',
		[volunteer.id]
	);
	if (Number(checkedIn?.n) > 0) {
		throw hasDependents([{ kind: 'volunteer_assignment', count: Number(checkedIn?.n) }]);
	}
	await db.transaction(async (tx) => {
		await releaseAssignments(tx, volunteer.id, ctx.now());
		await tx.run('DELETE FROM volunteers WHERE id = ?', [volunteer.id]);
	});
	return null;
}

export const volunteerCommands = {
	list_volunteers: { access: 'user', handler: listVolunteers },
	get_volunteer: { access: 'user', handler: getVolunteer },
	create_volunteer: { access: 'user', handler: createVolunteer },
	update_volunteer: { access: 'user', handler: updateVolunteer },
	delete_volunteer: { access: 'user', handler: deleteVolunteer },
	set_volunteer_status: { access: 'user', handler: setVolunteerStatus }
} as const;
