/**
 * Scheduled activity commands (ADM-012..ADM-014). Legacy: `src/Entity/ScheduledActivity.php`,
 * `ScheduledActivityCrudController.php`, `ScheduledActivityRepository.php`,
 * `src/Validator/NoOverlappingSchedules*.php`, `ScheduledActivityVoter.php`.
 * - Visible to their submitter and to the creators of the event (non-admins).
 * - Accept/reject need authentication and ownership of the event (OQ-001); accept refuses
 *   final states and compares other proposals by scheduled-activity id (OQ-014).
 * - No edit, no delete (legacy).
 */
import type {
	Paginated,
	ScheduledActivity,
	ScheduledActivitySort,
	ScheduledActivityState,
	Violation
} from '#lib/types.ts';
import { SCHEDULED_ACTIVITY_STATES } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { creatorIds, ownedBy, paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { conflict, notFound, validationFailed } from '../errors.ts';
import { readListParams } from '../list.ts';
import {
	canChangeState,
	denyUnlessGranted,
	isAdmin,
	ownerScope,
	requireUser
} from '../permissions.ts';
import { dbToApiDateTime, formatDbDateTime, newId, toBool } from '../sql.ts';
import { collectViolations, optionalId, requiredId } from '../validation.ts';
import { BOOTH_LABEL_SQL } from './booths.ts';

const SORTS: Record<ScheduledActivitySort, string> = {
	starts_at: 'ts.starts_at',
	state: 'sa.state',
	activity_name: 'a.name COLLATE NOCASE',
	created_at: 'sa.created_at'
};

const COLUMNS = `sa.id, sa.state, sa.activity_id, a.name AS activity_name, sa.time_slot_id,
	ts.event_id, e.name AS event_name, ts.booth_id, b.name AS booth_name, ${BOOTH_LABEL_SQL} AS booth_label,
	ts.starts_at, ts.ends_at, sa.submitted_by_id, u.username AS submitted_by_username,
	(SELECT COUNT(*) FROM attendees at WHERE at.scheduled_activity_id = sa.id) AS attendees_count,
	sa.created_at, sa.updated_at`;
const FROM = `scheduled_activities sa JOIN activities a ON a.id = sa.activity_id
	JOIN time_slots ts ON ts.id = sa.time_slot_id JOIN events e ON e.id = ts.event_id
	JOIN booths b ON b.id = ts.booth_id JOIN rooms r ON r.id = b.room_id
	JOIN floors f ON f.id = r.floor_id JOIN venues v ON v.id = f.venue_id
	LEFT JOIN users u ON u.id = sa.submitted_by_id`;

/** `ScheduleActivityState::getColor()` (BR-015). */
export const STATE_COLORS: Record<ScheduledActivityState, string> = {
	created: '#343a40',
	pending_review: '#ffc107',
	rejected: '#dc3545',
	accepted: '#198754'
};

function toScheduledActivity(row: Row): ScheduledActivity {
	const state = String(row.state) as ScheduledActivityState;
	return {
		id: String(row.id),
		state,
		activity_id: String(row.activity_id),
		activity_name: String(row.activity_name),
		time_slot_id: String(row.time_slot_id),
		event_id: String(row.event_id),
		event_name: String(row.event_name),
		booth_id: String(row.booth_id),
		booth_name: String(row.booth_name),
		booth_label: String(row.booth_label),
		starts_at: dbToApiDateTime(row.starts_at),
		ends_at: dbToApiDateTime(row.ends_at),
		submitted_by_id: row.submitted_by_id === null ? null : String(row.submitted_by_id),
		submitted_by_username:
			row.submitted_by_username === null ? null : String(row.submitted_by_username),
		can_change_state: canChangeState(state),
		attendees_count: Number(row.attendees_count),
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

export async function findScheduledActivity(db: SqlDriver, id: string): Promise<ScheduledActivity> {
	const row = await db.get(`SELECT ${COLUMNS} FROM ${FROM} WHERE sa.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return toScheduledActivity(row);
}

export async function scheduleSubject(db: SqlDriver, schedule: ScheduledActivity) {
	return {
		creator_ids: await creatorIds(db, 'event_creators', schedule.event_id),
		submitted_by_id: schedule.submitted_by_id,
		schedule_state: schedule.state
	};
}

export async function listScheduledActivities(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<ScheduledActivity>> {
	const user = requireUser(ctx);
	const list = readListParams(args, Object.keys(SORTS) as ScheduledActivitySort[], {
		sort: 'starts_at',
		direction: 'asc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	const scope = ownerScope(user);
	if (scope) {
		where.push(`(sa.submitted_by_id = ? OR ${ownedBy('event_creators', 'ts.event_id')})`);
		params.push(scope, scope);
	}
	for (const [arg, column] of [
		['eventId', 'ts.event_id'],
		['timeSlotId', 'sa.time_slot_id'],
		['activityId', 'sa.activity_id']
	] as const) {
		const value = optionalId(args, arg);
		if (value) {
			where.push(`${column} = ?`);
			params.push(value);
		}
	}
	if (args.has('state') && args.value('state') !== null) {
		where.push('sa.state = ?');
		params.push(args.oneOf('state', SCHEDULED_ACTIVITY_STATES));
	}
	return paginate(
		db,
		list,
		{
			select: COLUMNS,
			from: FROM,
			where,
			params,
			sorts: SORTS,
			tieBreaker: 'sa.id',
			searchColumns: ['a.name', 'e.name', 'b.name', 'u.username']
		},
		toScheduledActivity
	);
}

export async function getScheduledActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<ScheduledActivity> {
	requireUser(ctx);
	const schedule = await findScheduledActivity(db, args.string('scheduledActivityId'));
	denyUnlessGranted(ctx, 'scheduled_activity.view', await scheduleSubject(db, schedule));
	return schedule;
}

/** BR-009 (`NoOverlappingSchedules`): another schedule of the slot is already accepted. */
export async function slotHasAcceptedSchedule(db: SqlDriver, timeSlotId: string): Promise<boolean> {
	return !!(await db.get(
		"SELECT id FROM scheduled_activities WHERE time_slot_id = ? AND state = 'accepted' LIMIT 1",
		[timeSlotId]
	));
}

/**
 * Inserts a schedule in state `created`, then BR-011: `pending_review` when the submitter's e-mail
 * is confirmed (always true for the local administrator).
 */
export async function insertScheduledActivity(
	tx: SqlDriver,
	activityId: string,
	timeSlotId: string,
	submittedById: string | null,
	now: Date
): Promise<string> {
	let state: ScheduledActivityState = 'created';
	if (submittedById) {
		const submitter = await tx.get('SELECT email_confirmed_at FROM users WHERE id = ?', [
			submittedById
		]);
		if (submitter && submitter.email_confirmed_at !== null) {
			state = 'pending_review';
		}
	}
	const id = newId();
	const timestamp = formatDbDateTime(now);
	await tx.run(
		`INSERT INTO scheduled_activities (id, state, activity_id, time_slot_id, submitted_by_id,
			created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)`,
		[id, state, activityId, timeSlotId, submittedById, timestamp, timestamp]
	);
	return id;
}

/**
 * ADM-012. The activity must be one the user can see (owner, OQ-004). `submitted_by` = the current
 * user (legacy left it null, which made the schedule invisible to its non-admin author; BR-011
 * then applies).
 *
 * Slot rules (F-04): admins and creators of the slot's event may use any slot of it; other users
 * get the same slots as `list_time_slot_options` and the public submission (BR-017, OQ-026,
 * OQ-010): a slot of an unpublished event is reported as unknown (no leak of the event), a slot
 * that is not open or whose event refuses proposals is refused. BR-009 is checked again inside
 * the write transaction (F-30).
 */
export async function createScheduledActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<ScheduledActivity> {
	const user = requireUser(ctx);
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const activityId = requiredId(payload, 'activity_id', violations);
	const timeSlotId = requiredId(payload, 'time_slot_id', violations);
	if (activityId) {
		if (await db.get('SELECT id FROM activities WHERE id = ?', [activityId])) {
			denyUnlessGranted(ctx, 'activity.view', {
				creator_ids: await creatorIds(db, 'activity_creators', activityId)
			});
		} else {
			violations.push({ field: 'activity_id', message: 'validators.not_found' });
		}
	}
	if (timeSlotId) {
		const slot = await db.get(
			`SELECT ts.id, ts.event_id, ts.is_open, e.is_published, e.allow_activity_registration
			FROM time_slots ts JOIN events e ON e.id = ts.event_id WHERE ts.id = ?`,
			[timeSlotId]
		);
		const owner =
			!!slot &&
			(isAdmin(user) ||
				(await creatorIds(db, 'event_creators', String(slot.event_id))).includes(user.id));
		if (!slot || (!owner && !toBool(slot.is_published))) {
			violations.push({ field: 'time_slot_id', message: 'validators.not_found' });
		} else if (await slotHasAcceptedSchedule(db, timeSlotId)) {
			violations.push(...SCHEDULE_OVERLAP);
		} else if (!owner && (!toBool(slot.is_open) || !toBool(slot.allow_activity_registration))) {
			violations.push({
				field: 'time_slot_id',
				message: 'event.error.cannot_submit_activity_to_slot'
			});
		}
	}
	collectViolations(violations);
	const id = await db.transaction(async (tx) => {
		// F-30: a concurrent accept may have happened since the check above.
		if (await slotHasAcceptedSchedule(tx, timeSlotId)) {
			throw validationFailed(SCHEDULE_OVERLAP);
		}
		return insertScheduledActivity(tx, activityId, timeSlotId, user.id, ctx.now());
	});
	return findScheduledActivity(db, id);
}

/** BR-009 violations. */
const SCHEDULE_OVERLAP: Violation[] = [
	{ field: 'activity_id', message: 'validators.schedule_overlap' },
	{ field: 'time_slot_id', message: '' }
];

async function loadForValidation(ctx: CommandContext, db: SqlDriver, args: Args) {
	requireUser(ctx);
	const schedule = await findScheduledActivity(db, args.string('scheduledActivityId'));
	// OQ-001: authentication + ownership of the event (CAN_VALIDATE_SCHEDULE without the state
	// part, which is reported below as a `conflict`).
	denyUnlessGranted(ctx, 'event.edit', {
		creator_ids: await creatorIds(db, 'event_creators', schedule.event_id)
	});
	return schedule;
}

/**
 * BR-013 + OQ-014: refuses a final state (`errors.schedule_state_final`) and a slot where another
 * schedule is already accepted (`errors.schedule_conflict`); otherwise, in one transaction, rejects
 * every other changeable schedule of the slot and accepts this one.
 */
export async function acceptScheduledActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<ScheduledActivity> {
	const schedule = await loadForValidation(ctx, db, args);
	if (!schedule.can_change_state) {
		throw conflict('errors.schedule_state_final');
	}
	const now = formatDbDateTime(ctx.now());
	await db.transaction(async (tx) => {
		const accepted = await tx.get(
			"SELECT id FROM scheduled_activities WHERE time_slot_id = ? AND id <> ? AND state = 'accepted'",
			[schedule.time_slot_id, schedule.id]
		);
		if (accepted) {
			throw conflict('errors.schedule_conflict');
		}
		await tx.run(
			`UPDATE scheduled_activities SET state = 'rejected', updated_at = ?
			WHERE time_slot_id = ? AND id <> ? AND state IN ('created', 'pending_review')`,
			[now, schedule.time_slot_id, schedule.id]
		);
		await tx.run(
			"UPDATE scheduled_activities SET state = 'accepted', updated_at = ? WHERE id = ?",
			[now, schedule.id]
		);
	});
	return findScheduledActivity(db, schedule.id);
}

/**
 * QUIRKS-1 Q-24: the proposals that accepting `scheduledActivityId` would reject (BR-013), for the
 * confirmation dialog: the other schedules of the same slot in `created`/`pending_review`, by
 * `created_at`, then `rowid`. Same checks as `accept_scheduled_activity` (`not_found`, then
 * `forbidden` unless admin or creator of the event) but no state error: an empty list when
 * accepting would fail (target in a final state, or another schedule of the slot already
 * accepted). Read-only.
 */
export async function previewAcceptScheduledActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<ScheduledActivity[]> {
	const schedule = await loadForValidation(ctx, db, args);
	const accepted = await db.get(
		"SELECT id FROM scheduled_activities WHERE time_slot_id = ? AND id <> ? AND state = 'accepted'",
		[schedule.time_slot_id, schedule.id]
	);
	if (!schedule.can_change_state || accepted) {
		return [];
	}
	const rows = await db.query(
		`SELECT ${COLUMNS} FROM ${FROM}
		WHERE sa.time_slot_id = ? AND sa.id <> ? AND sa.state IN ('created', 'pending_review')
		ORDER BY sa.created_at, sa.rowid`,
		[schedule.time_slot_id, schedule.id]
	);
	return rows.map(toScheduledActivity);
}

/**
 * BR-014: an accepted schedule cannot be rejected (`errors.schedule_already_accepted`); rejecting
 * a rejected one changes nothing (legacy silent no-op).
 */
export async function rejectScheduledActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<ScheduledActivity> {
	const schedule = await loadForValidation(ctx, db, args);
	if (schedule.state === 'accepted') {
		throw conflict('errors.schedule_already_accepted');
	}
	if (schedule.can_change_state) {
		await db.run(
			"UPDATE scheduled_activities SET state = 'rejected', updated_at = ? WHERE id = ?",
			[formatDbDateTime(ctx.now()), schedule.id]
		);
	}
	return findScheduledActivity(db, schedule.id);
}

export const scheduledActivityCommands = {
	list_scheduled_activities: { access: 'user', handler: listScheduledActivities },
	get_scheduled_activity: { access: 'user', handler: getScheduledActivity },
	create_scheduled_activity: { access: 'user', handler: createScheduledActivity },
	accept_scheduled_activity: { access: 'user', handler: acceptScheduledActivity },
	preview_accept_scheduled_activity: { access: 'user', handler: previewAcceptScheduledActivity },
	reject_scheduled_activity: { access: 'user', handler: rejectScheduledActivity }
} as const;
