/**
 * Volunteers' side (V-06, V-10, V-15, docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.8): the
 * public registration form, "Mon bénévolat", self sign-up and withdrawals. A volunteer acts on
 * **their own** application (`volunteers.user_id` = current user) without any permission; in the
 * local targets the current user is the local administrator (D-4).
 */
import type {
	Id,
	MyVolunteerApplication,
	MyVolunteerAssignment,
	MyVolunteering,
	OpenVolunteerShift,
	PublicVolunteerTeam,
	Violation,
	VolunteerAssignment,
	VolunteerRegistrationPage,
	VolunteerStatus
} from '#lib/types.ts';
import type { Args } from '../args.ts';
import type { AutoCreatedUser, CommandContext } from '../context.ts';
import type { Row, SqlDriver } from '../driver.ts';
import { conflict, forbidden, notFound } from '../errors.ts';
import { requireUser } from '../permissions.ts';
import {
	dbToApiDateTime,
	formatDbDateTime,
	newId,
	parseJson,
	toBool,
	toNullableString
} from '../sql.ts';
import { collectViolations, nullableText, requiredText } from '../validation.ts';
import {
	createSubmitterAccount,
	notifyCreated,
	publishedEventWhere,
	resolveSubmitter,
	toSummary,
	type Submitter
} from './public.ts';
import {
	ASSIGNMENT_COLUMNS,
	ASSIGNMENT_FROM,
	availabilities,
	changeVolunteerStatus,
	checkEventTeams,
	findAssignment,
	findAssignmentContext,
	findShift,
	freeText,
	hasConfirmedOverlap,
	isAvailable,
	loadVolunteerExtras,
	removeAssignment,
	SHIFT_COLUMNS,
	SHIFT_FROM,
	stringSet,
	toAssignment,
	toShifts,
	toVolunteerBase,
	VOLUNTEER_COLUMNS,
	VOLUNTEER_FROM,
	writeVolunteerLists
} from './volunteer-common.ts';

async function publicTeams(db: SqlDriver, eventId: Id): Promise<PublicVolunteerTeam[]> {
	const rows = await db.query(
		`SELECT id, name, description, color FROM volunteer_teams WHERE event_id = ?
		ORDER BY name COLLATE NOCASE, id`,
		[eventId]
	);
	return rows.map((row) => ({
		id: String(row.id),
		name: String(row.name),
		description: String(row.description ?? ''),
		color: toNullableString(row.color)
	}));
}

/** The application of a user on an event, as a row, or `undefined`. */
async function applicationRow(
	db: SqlDriver,
	eventId: Id,
	userId: Id | null | undefined
): Promise<Row | undefined> {
	if (!userId) {
		return undefined;
	}
	return db.get(
		`SELECT ${VOLUNTEER_COLUMNS} FROM ${VOLUNTEER_FROM} WHERE vo.event_id = ? AND vo.user_id = ?`,
		[eventId, userId]
	);
}

async function toApplication(db: SqlDriver, row: Row): Promise<MyVolunteerApplication> {
	const base = toVolunteerBase(row);
	const extras = await loadVolunteerExtras(db, [base.id]);
	const teams = extras.teams.get(base.id) ?? [];
	return {
		id: base.id,
		event_id: base.event_id,
		name: base.name,
		email: base.email,
		phone: base.phone,
		skills: base.skills,
		message: base.message,
		status: base.status,
		team_ids: teams.map((team) => team.id),
		teams,
		availabilities: extras.availabilities.get(base.id) ?? [],
		created_at: base.created_at,
		updated_at: base.updated_at
	};
}

async function findApplication(db: SqlDriver, id: Id): Promise<MyVolunteerApplication> {
	const row = await db.get(`SELECT ${VOLUNTEER_COLUMNS} FROM ${VOLUNTEER_FROM} WHERE vo.id = ?`, [
		id
	]);
	if (!row) {
		throw notFound();
	}
	return toApplication(db, row);
}

// ---------------------------------------------------------------------------------------------
// Public registration (V-06, BR-V-06, BR-V-07)

/** What the public form needs. `not_found` for an unknown or unpublished slug. */
export async function getVolunteerRegistration(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerRegistrationPage> {
	const eventRow = await publishedEventWhere(db, 'e.slug = ?', args.string('slug'));
	const eventId = String(eventRow.id);
	const flags = await db.get('SELECT allow_volunteer_registration FROM events WHERE id = ?', [
		eventId
	]);
	const application = await applicationRow(db, eventId, ctx.user?.id);
	return {
		event: toSummary(eventRow),
		is_open: toBool(flags?.allow_volunteer_registration ?? 0),
		teams: await publicTeams(db, eventId),
		application_status: application ? (String(application.status) as VolunteerStatus) : null
	};
}

/**
 * BR-V-07 order: `not_found` (unknown or unpublished event) → `conflict`
 * `event.error.cannot_register_volunteer` (registration closed) → `conflict`
 * `errors.volunteer_already_registered` (the context user already applied, BR-V-06) → validation
 * (`email` like `register_attendee`, then `name`, `phone`, `skills`, `team_ids`, `availabilities`)
 * → one transaction (account creation for an unknown e-mail, application `pending`).
 */
export async function registerVolunteer(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<MyVolunteerApplication> {
	const eventId = args.string('eventId');
	const payload = args.object('payload');
	const eventRow = await publishedEventWhere(db, 'e.id = ?', eventId);
	const flags = await db.get('SELECT allow_volunteer_registration FROM events WHERE id = ?', [
		eventId
	]);
	if (!toBool(flags?.allow_volunteer_registration ?? 0)) {
		throw conflict('event.error.cannot_register_volunteer');
	}
	if (await applicationRow(db, eventId, ctx.user?.id)) {
		throw conflict('errors.volunteer_already_registered');
	}
	const violations: Violation[] = [];
	const submitter = await resolveSubmitter(ctx, db, args, payload, violations);
	const name = requiredText(payload, 'name', violations);
	const phone = nullableText(payload, 'phone', violations);
	const skills = stringSet(payload, 'skills', violations, true);
	const team_ids = stringSet(payload, 'team_ids', violations, false);
	await checkEventTeams(db, String(eventRow.id), team_ids, 'team_ids', violations);
	const periods = availabilities(payload, 'availabilities', violations);
	const message = freeText(payload, 'message');
	collectViolations(violations);
	const who = submitter as Submitter;

	const created = await db.transaction(async (tx) => {
		const account = who.userId ? null : await createSubmitterAccount(tx, who, ctx.now());
		const userId = who.userId ?? (account as AutoCreatedUser).id;
		const id = newId();
		const now = formatDbDateTime(ctx.now());
		await tx.run(
			`INSERT INTO volunteers (id, event_id, user_id, name, email, phone, skills, message, notes,
				status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '', 'pending', ?, ?)`,
			[id, eventId, userId, name, who.email, phone, JSON.stringify(skills), message, now, now]
		);
		await writeVolunteerLists(tx, id, team_ids, periods, newId);
		return { account, id };
	});
	await notifyCreated(ctx, db, created.account);
	return findApplication(db, created.id);
}

// ---------------------------------------------------------------------------------------------
// "Mon bénévolat" (V-15)

const OWN_ASSIGNMENT_COLUMNS = `a.id, a.shift_id, a.status, a.checked_in_at, a.checked_out_at, a.no_show,
	vs.starts_at, vs.ends_at, vp.name AS post_name, vp.instructions AS post_instructions,
	vt.name AS team_name, vp.booth_id`;

export async function getMyVolunteering(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<MyVolunteering> {
	const user = requireUser(ctx);
	const eventRow = await publishedEventWhere(db, 'e.slug = ?', args.string('slug'));
	const eventId = String(eventRow.id);
	const flags = await db.get('SELECT allow_volunteer_registration FROM events WHERE id = ?', [
		eventId
	]);
	const row = await applicationRow(db, eventId, user.id);
	const result: MyVolunteering = {
		event: toSummary(eventRow),
		allow_volunteer_registration: toBool(flags?.allow_volunteer_registration ?? 0),
		application: row ? await toApplication(db, row) : null,
		assignments: [],
		open_shifts: [],
		planned_minutes: 0,
		worked_minutes: 0
	};
	const application = result.application;
	if (!application) {
		return result;
	}

	const ownRows = await db.query(
		`SELECT ${ASSIGNMENT_COLUMNS} FROM ${ASSIGNMENT_FROM} WHERE a.volunteer_id = ?
		ORDER BY vs.starts_at, a.id`,
		[application.id]
	);
	const figures = ownRows.map(toAssignment);
	result.planned_minutes = figures.reduce((sum, a) => sum + a.planned_minutes, 0);
	result.worked_minutes = figures.reduce((sum, a) => sum + a.worked_minutes, 0);
	const shiftRows = await db.query(
		`SELECT ${SHIFT_COLUMNS} FROM ${SHIFT_FROM} WHERE vt.event_id = ?
		ORDER BY vs.starts_at, vp.name COLLATE NOCASE, vs.id`,
		[eventId]
	);
	const shifts = await toShifts(db, shiftRows);
	const mine = await db.query(
		`SELECT ${OWN_ASSIGNMENT_COLUMNS} FROM volunteer_assignments a
		JOIN volunteer_shifts vs ON vs.id = a.shift_id JOIN volunteer_posts vp ON vp.id = vs.post_id
		JOIN volunteer_teams vt ON vt.id = vp.team_id WHERE a.volunteer_id = ?
		ORDER BY vs.starts_at, vp.name COLLATE NOCASE, a.id`,
		[application.id]
	);
	result.assignments = mine.map((a): MyVolunteerAssignment => ({
		id: String(a.id),
		shift_id: String(a.shift_id),
		status: String(a.status) as MyVolunteerAssignment['status'],
		checked_in_at: a.checked_in_at === null ? null : dbToApiDateTime(a.checked_in_at),
		checked_out_at: a.checked_out_at === null ? null : dbToApiDateTime(a.checked_out_at),
		no_show: toBool(a.no_show),
		starts_at: dbToApiDateTime(a.starts_at),
		ends_at: dbToApiDateTime(a.ends_at),
		post_name: String(a.post_name),
		post_instructions: String(a.post_instructions ?? ''),
		team_name: String(a.team_name),
		booth_label: shifts.find((s) => s.id === String(a.shift_id))?.booth_label ?? null,
		can_withdraw: a.checked_in_at === null
	}));
	if (application.status !== 'accepted') {
		return result;
	}
	const taken = new Set(result.assignments.map((a) => a.shift_id));
	const postRows = await db.query(
		`SELECT vp.id, vp.instructions, vp.required_skills FROM volunteer_posts vp
		JOIN volunteer_teams vt ON vt.id = vp.team_id WHERE vt.event_id = ?`,
		[eventId]
	);
	const postInfo = new Map(postRows.map((p) => [String(p.id), p]));
	for (const shift of shifts) {
		if (!shift.is_open || taken.has(shift.id)) {
			continue;
		}
		const post = postInfo.get(shift.post_id);
		const open: OpenVolunteerShift = {
			id: shift.id,
			post_id: shift.post_id,
			post_name: shift.post_name,
			post_instructions: String(post?.instructions ?? ''),
			required_skills: parseJson<string[]>(post?.required_skills ?? null, []),
			team_id: shift.team_id,
			team_name: shift.team_name,
			team_color: shift.team_color,
			booth_label: shift.booth_label,
			starts_at: shift.starts_at,
			ends_at: shift.ends_at,
			capacity: shift.capacity,
			confirmed_count: shift.confirmed_count,
			waitlisted_count: shift.waitlisted_count,
			fill_status: shift.fill_status,
			overlaps: await hasConfirmedOverlap(db, application.id, shift),
			available: await isAvailable(db, application.id, shift)
		};
		result.open_shifts.push(open);
	}
	return result;
}

/**
 * BR-V-10: `not_found` (shift; then no application of the user on its event) → `conflict`
 * `errors.volunteer_not_accepted` → `errors.volunteer_shift_closed` → `errors.volunteer_already_assigned`
 * → `errors.volunteer_overlap` → `errors.volunteer_unavailable` (never forced); a full shift gives
 * a `waitlisted` assignment.
 */
export async function signUpVolunteerShift(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerAssignment> {
	const user = requireUser(ctx);
	const shift = await findShift(db, args.string('shiftId'));
	const application = await db.get(
		'SELECT id, status FROM volunteers WHERE event_id = ? AND user_id = ?',
		[shift.event_id, user.id]
	);
	if (!application) {
		throw notFound();
	}
	const volunteerId = String(application.id);
	const id = await db.transaction(async (tx) => {
		if (application.status !== 'accepted') {
			throw conflict('errors.volunteer_not_accepted');
		}
		if (!shift.is_open) {
			throw conflict('errors.volunteer_shift_closed');
		}
		if (
			await tx.get('SELECT id FROM volunteer_assignments WHERE shift_id = ? AND volunteer_id = ?', [
				shift.id,
				volunteerId
			])
		) {
			throw conflict('errors.volunteer_already_assigned');
		}
		if (await hasConfirmedOverlap(tx, volunteerId, shift)) {
			throw conflict('errors.volunteer_overlap');
		}
		if (!(await isAvailable(tx, volunteerId, shift))) {
			throw conflict('errors.volunteer_unavailable');
		}
		const full =
			Number(
				(
					await tx.get<{ n: number }>(
						"SELECT COUNT(*) AS n FROM volunteer_assignments WHERE shift_id = ? AND status = 'confirmed'",
						[shift.id]
					)
				)?.n ?? 0
			) >= shift.capacity;
		const assignmentId = newId();
		const now = formatDbDateTime(ctx.now());
		await tx.run(
			`INSERT INTO volunteer_assignments (id, shift_id, volunteer_id, status, created_at, updated_at)
			VALUES (?, ?, ?, ?, ?, ?)`,
			[assignmentId, shift.id, volunteerId, full ? 'waitlisted' : 'confirmed', now, now]
		);
		return assignmentId;
	});
	return findAssignment(db, id);
}

/**
 * BR-V-11 by the volunteer: `not_found` → `forbidden` (not their assignment) → `conflict`
 * `errors.volunteer_already_checked_in` → deleted, the waiting list promoted.
 */
export async function withdrawVolunteerShift(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	const user = requireUser(ctx);
	const found = await findAssignmentContext(db, args.string('assignmentId'));
	if (found.volunteer_user_id !== user.id) {
		throw forbidden();
	}
	if (found.assignment.checked_in_at) {
		throw conflict('errors.volunteer_already_checked_in');
	}
	await db.transaction((tx) => removeAssignment(tx, found.assignment, ctx.now()));
	return null;
}

/**
 * BR-V-13 by the volunteer: `not_found` → `forbidden` (not their application) → `conflict`
 * `errors.volunteer_application_closed` (already `rejected` or `withdrawn`) → `withdrawn`, the
 * assignments that are not checked in deleted (waiting lists promoted).
 */
export async function withdrawVolunteerApplication(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<MyVolunteerApplication> {
	const user = requireUser(ctx);
	const row = await db.get('SELECT id, user_id, status FROM volunteers WHERE id = ?', [
		args.string('volunteerId')
	]);
	if (!row) {
		throw notFound();
	}
	if (toNullableString(row.user_id) !== user.id) {
		throw forbidden();
	}
	if (row.status === 'rejected' || row.status === 'withdrawn') {
		throw conflict('errors.volunteer_application_closed');
	}
	await db.transaction((tx) => changeVolunteerStatus(tx, String(row.id), 'withdrawn', ctx.now()));
	return findApplication(db, String(row.id));
}

export const volunteerPublicCommands = {
	get_volunteer_registration: { access: 'public', handler: getVolunteerRegistration },
	register_volunteer: { access: 'public', handler: registerVolunteer },
	get_my_volunteering: { access: 'user', handler: getMyVolunteering },
	sign_up_volunteer_shift: { access: 'user', handler: signUpVolunteerShift },
	withdraw_volunteer_shift: { access: 'user', handler: withdrawVolunteerShift },
	withdraw_volunteer_application: { access: 'user', handler: withdrawVolunteerApplication }
} as const;
