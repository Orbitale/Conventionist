/**
 * Attendees (ADM-021). D-3 / OQ-009: read-only list, visible to admins and to the creators of the
 * event, per scheduled activity (legacy exposed a full CRUD of every attendee to any user).
 * Registrations are created by `register_attendee` (public.ts).
 */
import type { Attendee, AttendeeSort, Paginated } from '#lib/types.ts';
import type { Args } from '../args.ts';
import { ownedBy, paginate } from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { readListParams } from '../list.ts';
import { ownerScope, requireUser } from '../permissions.ts';
import { optionalId } from '../validation.ts';

const SORTS: Record<AttendeeSort, string> = {
	name: 'at.name COLLATE NOCASE',
	number_of_attendees: 'at.number_of_attendees'
};

export function toAttendee(row: Row): Attendee {
	return {
		id: String(row.id),
		name: String(row.name),
		number_of_attendees: Number(row.number_of_attendees),
		scheduled_activity_id: String(row.scheduled_activity_id),
		registered_by_id: String(row.registered_by_id),
		registered_by_username: String(row.registered_by_username)
	};
}

export const ATTENDEE_COLUMNS = `at.id, at.name, at.number_of_attendees, at.scheduled_activity_id,
	at.registered_by_id, u.username AS registered_by_username`;

export async function listAttendees(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<Attendee>> {
	const user = requireUser(ctx);
	const list = readListParams(args, Object.keys(SORTS) as AttendeeSort[], {
		sort: 'name',
		direction: 'asc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	const scope = ownerScope(user);
	if (scope) {
		where.push(ownedBy('event_creators', 'ts.event_id'));
		params.push(scope);
	}
	const scheduledActivityId = optionalId(args, 'scheduledActivityId');
	if (scheduledActivityId) {
		where.push('at.scheduled_activity_id = ?');
		params.push(scheduledActivityId);
	}
	return paginate(
		db,
		list,
		{
			select: ATTENDEE_COLUMNS,
			from: `attendees at JOIN users u ON u.id = at.registered_by_id
				JOIN scheduled_activities sa ON sa.id = at.scheduled_activity_id
				JOIN time_slots ts ON ts.id = sa.time_slot_id`,
			where,
			params,
			sorts: SORTS,
			tieBreaker: 'at.id',
			searchColumns: ['at.name', 'u.username']
		},
		toAttendee
	);
}

export const attendeeCommands = {
	list_attendees: { access: 'user', handler: listAttendees }
} as const;
