/**
 * Calendar data (ADM-015..ADM-019). Legacy: `CalendarController.php`,
 * `Event::getCalendarResourceJson()` / `getCalendarSchedulesJson()`, `Floor/Room/Booth::
 * getCalendarResourceJson()`. Shapes for @event-calendar `resourceTimelineDay` (OQ-029).
 * - Unknown or non-owned event → `not_found` (legacy "Event not found.").
 * - `states` filter (BR-044): default the 4 states; an unknown value → `invalid_params` (OQ-033:
 *   no server error).
 * - Dates are local wall clock (OQ-011, no `tz` conversion).
 */
import type {
	CalendarData,
	CalendarEntry,
	CalendarResource,
	ScheduledActivityState
} from '#lib/types.ts';
import { SCHEDULED_ACTIVITY_STATES } from '#lib/types.ts';
import type { Args } from '../args.ts';
import type { CommandContext } from '../context.ts';
import type { SqlDriver } from '../driver.ts';
import { BackendError, invalidParams, notFound } from '../errors.ts';
import { isGranted, canChangeState, requireUser } from '../permissions.ts';
import { dbToApiDateTime } from '../sql.ts';
import { findEvent, upcomingEvents } from './events.ts';
import { STATE_COLORS } from './scheduled-activities.ts';

function readStates(args: Args): ScheduledActivityState[] {
	const value = args.value('states');
	if (value === undefined || value === null) {
		return [...SCHEDULED_ACTIVITY_STATES];
	}
	// Legacy accepted `filter_state[]=` or a comma-separated string.
	const list = typeof value === 'string' ? value.split(',') : args.stringList('states');
	const states = list.map((state) => state.trim()).filter((state) => state !== '');
	for (const state of states) {
		if (!(SCHEDULED_ACTIVITY_STATES as readonly string[]).includes(state)) {
			throw invalidParams(`Invalid argument \`states\`: unknown state "${state}"`);
		}
	}
	return states.length
		? SCHEDULED_ACTIVITY_STATES.filter((state) => states.includes(state))
		: [...SCHEDULED_ACTIVITY_STATES];
}

/** Floors → rooms → booths of a venue, in legacy collection order (insertion order). */
export async function calendarResources(
	db: SqlDriver,
	venueId: string
): Promise<CalendarResource[]> {
	const rows = await db.query(
		`SELECT f.id AS floor_id, f.name AS floor_name, r.id AS room_id, r.name AS room_name,
			b.id AS booth_id, b.name AS booth_name
		FROM floors f LEFT JOIN rooms r ON r.floor_id = f.id LEFT JOIN booths b ON b.room_id = r.id
		WHERE f.venue_id = ? ORDER BY f.rowid, r.rowid, b.rowid`,
		[venueId]
	);
	const floors: CalendarResource[] = [];
	const floorById = new Map<string, CalendarResource>();
	const roomById = new Map<string, CalendarResource>();
	for (const row of rows) {
		const floorId = String(row.floor_id);
		let floor = floorById.get(floorId);
		if (!floor) {
			floor = {
				id: floorId,
				title: String(row.floor_name),
				children: [],
				extendedProps: { slot_type: 'floor' }
			};
			floorById.set(floorId, floor);
			floors.push(floor);
		}
		if (row.room_id === null) {
			continue;
		}
		const roomId = String(row.room_id);
		let room = roomById.get(roomId);
		if (!room) {
			room = {
				id: roomId,
				title: String(row.room_name),
				children: [],
				extendedProps: { slot_type: 'room' }
			};
			roomById.set(roomId, room);
			floor.children?.push(room);
		}
		if (row.booth_id !== null) {
			room.children?.push({
				id: String(row.booth_id),
				title: String(row.booth_name),
				extendedProps: { slot_type: 'booth' }
			});
		}
	}
	return floors;
}

export async function getCalendarData(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<CalendarData> {
	const user = requireUser(ctx);
	const eventId = args.string('eventId');
	const states = readStates(args);
	// F-20a: only `not_found` is turned into "no such event"; other errors propagate (as in Rust).
	const event = await findEvent(db, eventId).catch((error: unknown) => {
		if (error instanceof BackendError && error.code === 'not_found') {
			return null;
		}
		throw error;
	});
	if (!event || !isGranted(user, 'event.view', event)) {
		throw notFound();
	}

	const slots = await db.query(
		`SELECT ts.id, ts.booth_id, ts.starts_at, ts.ends_at FROM time_slots ts WHERE ts.event_id = ?
		ORDER BY ts.starts_at, ts.rowid`,
		[event.id]
	);
	const schedules = await db.query(
		`SELECT sa.id, sa.state, sa.time_slot_id, a.name, a.description
		FROM scheduled_activities sa JOIN activities a ON a.id = sa.activity_id
		JOIN time_slots ts ON ts.id = sa.time_slot_id WHERE ts.event_id = ? ORDER BY sa.created_at, sa.rowid`,
		[event.id]
	);
	const canValidate = isGranted(user, 'event.edit', event);
	const entries: CalendarEntry[] = [];
	const hours = new Set<string>();
	for (const slot of slots) {
		const start = dbToApiDateTime(slot.starts_at);
		const end = dbToApiDateTime(slot.ends_at);
		hours.add(start.slice(11, 13));
		const slotSchedules = schedules.filter((s) => s.time_slot_id === slot.id);
		for (const schedule of slotSchedules) {
			const state = String(schedule.state) as ScheduledActivityState;
			if (!states.includes(state)) {
				continue;
			}
			const entry: CalendarEntry = {
				id: String(schedule.id),
				resourceId: String(slot.booth_id),
				title: String(schedule.name),
				start,
				end,
				color: STATE_COLORS[state],
				extendedProps: {
					type: 'activity',
					time_slot_id: String(slot.id),
					description: String(schedule.description ?? ''),
					state
				}
			};
			// BR-052.
			if (canValidate && canChangeState(state)) {
				entry.extendedProps.can_be_validated = true;
			}
			entries.push(entry);
		}
		if (!slotSchedules.length) {
			entries.push({
				id: String(slot.id),
				resourceId: String(slot.booth_id),
				title: '',
				start,
				end,
				color: '#000',
				extendedProps: { type: 'empty_slot', time_slot_id: String(slot.id) }
			});
		}
	}

	return {
		event,
		events: await upcomingEvents(ctx, db),
		resources: await calendarResources(db, event.venue_id),
		entries,
		hours: [...hours].sort(),
		filter_states: states,
		can_create_time_slots: canValidate
	};
}

export const calendarCommands = {
	get_calendar_data: { access: 'user', handler: getCalendarData }
} as const;
