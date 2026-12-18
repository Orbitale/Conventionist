/**
 * Volunteer shifts (V-04, V-05, docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.4). Editing
 * needs `volunteer_team.manage` on the shift's team; seeing them `volunteer.view`. Shifts may lie
 * outside the event's dates (set-up, tear-down: BR-V-01) and may be attached to an activity time
 * slot of the same event (BR-V-03).
 */
import type { Id, Paginated, Violation, VolunteerShift, VolunteerShiftSort } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, requireUser } from '../permissions.ts';
import { formatDbDateTime, fromBool, newId } from '../sql.ts';
import {
	collectViolations,
	optionalId,
	requiredDateTime,
	requiredId,
	validateDateRange
} from '../validation.ts';
import {
	applyViewScope,
	findShift,
	nonNegativeInteger,
	SHIFT_COLUMNS,
	SHIFT_FROM,
	teamSubject,
	toShifts,
	viewSubject
} from './volunteer-common.ts';

const SHIFT_SORTS: Record<VolunteerShiftSort, string> = {
	starts_at: 'vs.starts_at',
	post_name: 'vp.name COLLATE NOCASE',
	team_name: 'vt.name COLLATE NOCASE'
};

export async function listVolunteerShifts(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<VolunteerShift>> {
	requireUser(ctx);
	const list = readListParams(args, Object.keys(SHIFT_SORTS) as VolunteerShiftSort[], {
		sort: 'starts_at',
		direction: 'asc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	applyViewScope(ctx, 'vt.event_id', where, params);
	for (const [arg, column] of [
		['eventId', 'vt.event_id'],
		['teamId', 'vp.team_id'],
		['postId', 'vs.post_id']
	] as const) {
		const value = optionalId(args, arg);
		if (value) {
			where.push(`${column} = ?`);
			params.push(value);
		}
	}
	const page = await paginate(
		db,
		list,
		{
			select: SHIFT_COLUMNS,
			from: SHIFT_FROM,
			where,
			params,
			sorts: SHIFT_SORTS,
			tieBreaker: 'vs.id',
			searchColumns: ['vp.name', 'vt.name']
		},
		(row) => row
	);
	return { ...page, items: await toShifts(db, page.items) };
}

export async function getVolunteerShift(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerShift> {
	requireUser(ctx);
	const shift = await findShift(db, args.string('shiftId'));
	denyUnlessGranted(ctx, 'volunteer.view', await viewSubject(db, shift.event_id));
	return shift;
}

interface ShiftData {
	post_id: string;
	time_slot_id: string | null;
	starts_at: string;
	ends_at: string;
	min_volunteers: number;
	max_volunteers: number | null;
	is_open: boolean;
}

/**
 * Payload of create/update. Violations, in this order: `post_id` (required; unknown →
 * `validators.not_found`; update: another post → `validators.cannot_change`), `starts_at`,
 * `ends_at` (datetimes), BR-V-01 (`starts_at` `validators.starts_before_ends` + `ends_at`
 * `validators.ends_after_starts`), `min_volunteers`, `max_volunteers` (`validators.integer_invalid`;
 * `validators.max_below_min` when `max < min`), `time_slot_id` (unknown → `validators.not_found`,
 * another event → `validators.time_slot_not_in_event`). On create, an existing post the user
 * cannot manage → `forbidden` at once.
 */
async function readShiftPayload(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args,
	current: VolunteerShift | null
): Promise<ShiftData> {
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const post_id = requiredId(payload, 'post_id', violations);
	let eventId: string | null = null;
	if (post_id && current && post_id !== current.post_id) {
		violations.push({ field: 'post_id', message: 'validators.cannot_change' });
	} else if (post_id) {
		const post = await db.get(
			`SELECT vt.event_id, vp.team_id FROM volunteer_posts vp
			JOIN volunteer_teams vt ON vt.id = vp.team_id WHERE vp.id = ?`,
			[post_id]
		);
		if (!post) {
			violations.push({ field: 'post_id', message: 'validators.not_found' });
		} else {
			eventId = String(post.event_id);
			if (!current) {
				denyUnlessGranted(
					ctx,
					'volunteer_team.manage',
					await teamSubject(db, eventId, String(post.team_id))
				);
			}
		}
	}
	const starts_at = requiredDateTime(payload, 'starts_at', violations);
	const ends_at = requiredDateTime(payload, 'ends_at', violations);
	validateDateRange(starts_at, ends_at, violations);
	const min = nonNegativeInteger(payload, 'min_volunteers', violations, 1, false) ?? 1;
	const minValid = !violations.some((v) => v.field === 'min_volunteers');
	const max = nonNegativeInteger(payload, 'max_volunteers', violations, null, true);
	if (max !== null && minValid && max < min) {
		violations.push({ field: 'max_volunteers', message: 'validators.max_below_min' });
	}
	const is_open = payload.boolean('is_open', true);
	const time_slot_id = optionalId(payload, 'time_slot_id');
	if (time_slot_id) {
		const slot = await db.get('SELECT event_id FROM time_slots WHERE id = ?', [time_slot_id]);
		if (!slot) {
			violations.push({ field: 'time_slot_id', message: 'validators.not_found' });
		} else if (eventId !== null && String(slot.event_id) !== eventId) {
			violations.push({ field: 'time_slot_id', message: 'validators.time_slot_not_in_event' });
		}
	}
	collectViolations(violations);
	return {
		post_id,
		time_slot_id,
		starts_at: starts_at as string,
		ends_at: ends_at as string,
		min_volunteers: min,
		max_volunteers: max,
		is_open
	};
}

export async function createVolunteerShift(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerShift> {
	requireUser(ctx);
	const data = await readShiftPayload(ctx, db, args, null);
	const id = newId();
	const now = formatDbDateTime(ctx.now());
	await db.run(
		`INSERT INTO volunteer_shifts (id, post_id, time_slot_id, starts_at, ends_at, min_volunteers,
			max_volunteers, is_open, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
		[
			id,
			data.post_id,
			data.time_slot_id,
			data.starts_at,
			data.ends_at,
			data.min_volunteers,
			data.max_volunteers,
			fromBool(data.is_open),
			now,
			now
		]
	);
	return findShift(db, id);
}

export async function updateVolunteerShift(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerShift> {
	requireUser(ctx);
	const shift = await findShift(db, args.string('shiftId'));
	denyUnlessGranted(
		ctx,
		'volunteer_team.manage',
		await teamSubject(db, shift.event_id, shift.team_id)
	);
	const data = await readShiftPayload(ctx, db, args, shift);
	await db.run(
		`UPDATE volunteer_shifts SET time_slot_id = ?, starts_at = ?, ends_at = ?, min_volunteers = ?,
			max_volunteers = ?, is_open = ?, updated_at = ? WHERE id = ?`,
		[
			data.time_slot_id,
			data.starts_at,
			data.ends_at,
			data.min_volunteers,
			data.max_volunteers,
			fromBool(data.is_open),
			formatDbDateTime(ctx.now()),
			shift.id
		]
	);
	return findShift(db, shift.id);
}

export async function deleteVolunteerShift(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	requireUser(ctx);
	const shift = await findShift(db, args.string('shiftId'));
	denyUnlessGranted(
		ctx,
		'volunteer_team.manage',
		await teamSubject(db, shift.event_id, shift.team_id)
	);
	// BR-V-16.
	const count = shift.confirmed_count + shift.waitlisted_count;
	if (count > 0) {
		throw hasDependents([{ kind: 'volunteer_assignment', count }]);
	}
	await db.run('DELETE FROM volunteer_shifts WHERE id = ?', [shift.id]);
	return null;
}

/** Shifts of an event (planning order: `starts_at`, post name, id). */
export async function eventShifts(db: SqlDriver, eventId: Id): Promise<VolunteerShift[]> {
	const rows = await db.query(
		`SELECT ${SHIFT_COLUMNS} FROM ${SHIFT_FROM} WHERE vt.event_id = ?
		ORDER BY vs.starts_at, vp.name COLLATE NOCASE, vs.id`,
		[eventId]
	);
	return toShifts(db, rows);
}

export const volunteerShiftCommands = {
	list_volunteer_shifts: { access: 'user', handler: listVolunteerShifts },
	get_volunteer_shift: { access: 'user', handler: getVolunteerShift },
	create_volunteer_shift: { access: 'user', handler: createVolunteerShift },
	update_volunteer_shift: { access: 'user', handler: updateVolunteerShift },
	delete_volunteer_shift: { access: 'user', handler: deleteVolunteerShift }
} as const;
