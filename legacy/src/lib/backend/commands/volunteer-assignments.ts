/**
 * Assignments and attendance managed by the organisers and team leads (V-09, V-11, V-12,
 * docs/VOLUNTEERS.md; contract docs/COMMANDS.md §12.6). Every command needs
 * `volunteer_team.manage` on the team of the shift.
 */
import type { VolunteerAssignment, Violation } from '#lib/types.ts';
import type { Args } from '../args.ts';
import type { CommandContext } from '../context.ts';
import type { SqlDriver } from '../driver.ts';
import { conflict, notFound, validationFailed } from '../errors.ts';
import { denyUnlessGranted, requireUser } from '../permissions.ts';
import { apiToDbDateTime, formatDbDateTime, newId } from '../sql.ts';
import {
	confirmedCount,
	findAssignment,
	findAssignmentContext,
	findShift,
	hasConfirmedOverlap,
	isAvailable,
	removeAssignment,
	teamSubject
} from './volunteer-common.ts';

/** Loads an assignment and checks `volunteer_team.manage` on its team. */
async function managedAssignment(ctx: CommandContext, db: SqlDriver, args: Args) {
	requireUser(ctx);
	const found = await findAssignmentContext(db, args.string('assignmentId'));
	denyUnlessGranted(
		ctx,
		'volunteer_team.manage',
		await teamSubject(db, found.event_id, found.team_id)
	);
	return found.assignment;
}

/**
 * BR-V-09: `shiftId`, `volunteerId`, `force?` (default `false`). `not_found` (shift, then
 * volunteer) → `forbidden` → conflicts in this order: other event, already on the shift, not
 * accepted, overlap, full, unavailable (skipped with `force: true`). Result: a `confirmed`
 * assignment.
 */
export async function assignVolunteer(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerAssignment> {
	requireUser(ctx);
	const shiftId = args.string('shiftId');
	const volunteerId = args.string('volunteerId');
	const force = args.boolean('force', false);
	const shift = await findShift(db, shiftId);
	const volunteer = await db.get('SELECT id, event_id, status FROM volunteers WHERE id = ?', [
		volunteerId
	]);
	if (!volunteer) {
		throw notFound();
	}
	denyUnlessGranted(
		ctx,
		'volunteer_team.manage',
		await teamSubject(db, shift.event_id, shift.team_id)
	);
	const id = await db.transaction(async (tx) => {
		if (String(volunteer.event_id) !== shift.event_id) {
			throw conflict('errors.volunteer_wrong_event');
		}
		if (
			await tx.get('SELECT id FROM volunteer_assignments WHERE shift_id = ? AND volunteer_id = ?', [
				shift.id,
				volunteerId
			])
		) {
			throw conflict('errors.volunteer_already_assigned');
		}
		if (volunteer.status !== 'accepted') {
			throw conflict('errors.volunteer_not_accepted');
		}
		if (await hasConfirmedOverlap(tx, volunteerId, shift)) {
			throw conflict('errors.volunteer_overlap');
		}
		if ((await confirmedCount(tx, shift.id)) >= shift.capacity) {
			throw conflict('errors.volunteer_shift_full');
		}
		if (!force && !(await isAvailable(tx, volunteerId, shift))) {
			throw conflict('errors.volunteer_unavailable');
		}
		const assignmentId = newId();
		const now = formatDbDateTime(ctx.now());
		await tx.run(
			`INSERT INTO volunteer_assignments (id, shift_id, volunteer_id, status, created_at, updated_at)
			VALUES (?, ?, ?, 'confirmed', ?, ?)`,
			[assignmentId, shift.id, volunteerId, now, now]
		);
		return assignmentId;
	});
	return findAssignment(db, id);
}

/** BR-V-11: removes the assignment (even checked in) and promotes the waiting list. */
export async function unassignVolunteer(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<null> {
	const assignment = await managedAssignment(ctx, db, args);
	await db.transaction((tx) => removeAssignment(tx, assignment, ctx.now()));
	return null;
}

function requireConfirmed(assignment: VolunteerAssignment): void {
	if (assignment.status !== 'confirmed') {
		throw conflict('errors.volunteer_not_confirmed');
	}
}

/** BR-V-12 arrival: `checked_in_at` = now, `checked_out_at` = NULL, `no_show` = 0. */
export async function checkInVolunteer(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerAssignment> {
	const assignment = await managedAssignment(ctx, db, args);
	requireConfirmed(assignment);
	const now = formatDbDateTime(ctx.now());
	await db.run(
		`UPDATE volunteer_assignments SET checked_in_at = ?, checked_out_at = NULL, no_show = 0,
			updated_at = ? WHERE id = ?`,
		[now, now, assignment.id]
	);
	return findAssignment(db, assignment.id);
}

/**
 * BR-V-12 departure: `at?` (datetime, default now). Order: `not_found` → `forbidden` → `at`
 * unparsable (`validation_failed`, `at` `validators.datetime_invalid`) → not confirmed → not
 * checked in → `at` before the arrival (`validation_failed`, `at`
 * `validators.check_out_before_check_in`).
 */
export async function checkOutVolunteer(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerAssignment> {
	const assignment = await managedAssignment(ctx, db, args);
	const raw = args.optionalString('at');
	let at = formatDbDateTime(ctx.now());
	if (raw !== null && raw.trim() !== '') {
		const parsed = apiToDbDateTime(raw.trim());
		if (!parsed) {
			throw validationFailed([{ field: 'at', message: 'validators.datetime_invalid' }]);
		}
		at = parsed;
	}
	requireConfirmed(assignment);
	if (!assignment.checked_in_at) {
		throw conflict('errors.volunteer_not_checked_in');
	}
	if (at < assignment.checked_in_at.replace('T', ' ')) {
		const violations: Violation[] = [
			{ field: 'at', message: 'validators.check_out_before_check_in' }
		];
		throw validationFailed(violations);
	}
	await db.run('UPDATE volunteer_assignments SET checked_out_at = ?, updated_at = ? WHERE id = ?', [
		at,
		formatDbDateTime(ctx.now()),
		assignment.id
	]);
	return findAssignment(db, assignment.id);
}

/** BR-V-12 absence: arrival and departure cleared, `no_show` = 1. */
export async function markVolunteerNoShow(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerAssignment> {
	const assignment = await managedAssignment(ctx, db, args);
	requireConfirmed(assignment);
	await db.run(
		`UPDATE volunteer_assignments SET checked_in_at = NULL, checked_out_at = NULL, no_show = 1,
			updated_at = ? WHERE id = ?`,
		[formatDbDateTime(ctx.now()), assignment.id]
	);
	return findAssignment(db, assignment.id);
}

/** BR-V-12: arrival, departure and absence cleared. */
export async function resetVolunteerAttendance(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<VolunteerAssignment> {
	const assignment = await managedAssignment(ctx, db, args);
	requireConfirmed(assignment);
	await db.run(
		`UPDATE volunteer_assignments SET checked_in_at = NULL, checked_out_at = NULL, no_show = 0,
			updated_at = ? WHERE id = ?`,
		[formatDbDateTime(ctx.now()), assignment.id]
	);
	return findAssignment(db, assignment.id);
}

export const volunteerAssignmentCommands = {
	assign_volunteer: { access: 'user', handler: assignVolunteer },
	unassign_volunteer: { access: 'user', handler: unassignVolunteer },
	check_in_volunteer: { access: 'user', handler: checkInVolunteer },
	check_out_volunteer: { access: 'user', handler: checkOutVolunteer },
	mark_volunteer_no_show: { access: 'user', handler: markVolunteerNoShow },
	reset_volunteer_attendance: { access: 'user', handler: resetVolunteerAttendance }
} as const;
