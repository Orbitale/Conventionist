/**
 * Public site (PUB-001..PUB-007). Legacy: `src/Controller/Public/*`, `Event::getDays()` and the
 * `get*ForPublicView()` methods, `TimeSlot::canBeShownToPublic()`, `ScheduledActivity::
 * canBeRegisteredTo()`, `SubmitActivityToSlotType`, `RegisterAsActivityAttendeeType`.
 *
 * Decisions applied:
 * - OQ-010: unpublished events are hidden (`not_found`), in every target.
 * - OQ-015: event days = every calendar date from the start date to the end date, inclusive.
 * - OQ-026: proposals are refused when the event does not allow them.
 * - OQ-018 (web): an e-mail that belongs to an account requires being logged in as that account
 *   (`validators.email_requires_login` on `email`).
 * - OQ-019 + QUIRKS-1 Q-07: auto-created accounts get a unique username (local part, then `-1`,
 *   `-2`...), NO password (`password_set = 0`), an unconfirmed e-mail, and the web target sends
 *   them the verification e-mail whose link also sets the password
 *   (`ctx.services.onUserAutoCreated`). OQ-020: both flows use the `locale` param.
 * - D-4 (tauri/demo): everything is done as the local administrator; `email` is ignored.
 * - OQ-017: `number_of_attendees` ≥ 1; capacities are informative.
 *
 * Form-level violations (legacy global form errors) use `field: ""`.
 */
import type {
	Attendee,
	PublicEventSummary,
	PublicEventView,
	PublicScheduledActivity,
	PublicScheduledActivityPage,
	PublicTimeSlot,
	PublicTimeSlotPage,
	PublicVenue,
	Ref,
	ScheduledActivity,
	ScheduledActivityState,
	Violation
} from '#lib/types.ts';
import type { Args } from '../args.ts';
import { joinAddress } from '../common.ts';
import type { AutoCreatedUser, CommandContext } from '../context.ts';
import type { Row, SqlDriver } from '../driver.ts';
import { BackendError, conflict, notFound } from '../errors.ts';
import {
	dbToApiDateTime,
	formatDbDateTime,
	newId,
	toBool,
	toNullableNumber,
	toNullableString
} from '../sql.ts';
import {
	collectViolations,
	integerAtLeast,
	isValidEmail,
	optionalId,
	optionalPositiveInteger,
	requiredText,
	withPrefix
} from '../validation.ts';
import { insertActivity } from './activities.ts';
import { ATTENDEE_COLUMNS, toAttendee } from './attendees.ts';
import { upcomingThreshold } from './events.ts';
import { findScheduledActivity, insertScheduledActivity } from './scheduled-activities.ts';
import { CLOSED_FOR_PLANNING_SQL } from './time-slots.ts';

// ---------------------------------------------------------------------------------------------
// Events

export const SUMMARY_COLUMNS = `e.id, e.name, e.slug, e.description, e.starts_at, e.ends_at, e.is_online_event,
	e.allow_activity_registration, e.allow_attendee_registration, e.venue_id, v.name AS venue_name,
	v.city, v.address1, v.address2, v.zip_code, v.state, v.country`;

export function toSummary(row: Row): PublicEventSummary {
	return {
		id: String(row.id),
		name: String(row.name),
		slug: String(row.slug),
		description: String(row.description ?? ''),
		starts_at: dbToApiDateTime(row.starts_at),
		ends_at: dbToApiDateTime(row.ends_at),
		venue_name: String(row.venue_name),
		venue_city: toNullableString(row.city),
		venue_address: joinAddress(row),
		is_online_event: toBool(row.is_online_event),
		allow_activity_registration: toBool(row.allow_activity_registration),
		allow_attendee_registration: toBool(row.allow_attendee_registration)
	};
}

/** PUB-002: upcoming (BR-022) and published (OQ-010) events, by start date. */
export async function listPublicEvents(
	ctx: CommandContext,
	db: SqlDriver
): Promise<PublicEventSummary[]> {
	const rows = await db.query(
		`SELECT ${SUMMARY_COLUMNS} FROM events e JOIN venues v ON v.id = e.venue_id
		WHERE e.is_published = 1 AND e.starts_at >= ? ORDER BY e.starts_at, e.name COLLATE NOCASE, e.id`,
		[upcomingThreshold(ctx.now())]
	);
	return rows.map(toSummary);
}

export async function publishedEventWhere(
	db: SqlDriver,
	where: string,
	param: string
): Promise<Row> {
	const row = await db.get(
		`SELECT ${SUMMARY_COLUMNS} FROM events e JOIN venues v ON v.id = e.venue_id
		WHERE ${where} AND e.is_published = 1`,
		[param]
	);
	if (!row) {
		throw notFound();
	}
	return row;
}

/** BR-020 with OQ-015: dates `YYYY-MM-DD` from the start date to the end date, inclusive. */
export function eventDays(startsAt: string, endsAt: string): string[] {
	const days: string[] = [];
	const [y, m, d] = startsAt.slice(0, 10).split('-').map(Number);
	const last = endsAt.slice(0, 10);
	for (let i = 0; i < 3660; i++) {
		const date = new Date(Date.UTC(y, m - 1, d + i));
		const day = date.toISOString().slice(0, 10);
		if (day > last) {
			break;
		}
		days.push(day);
	}
	return days;
}

// ---------------------------------------------------------------------------------------------
// Time slots and accepted activities

const SLOT_COLUMNS = `ts.id, ts.starts_at, ts.ends_at, ts.is_open, ts.booth_id, b.name AS booth_name,
	b.allow_attendee_registration AS booth_allows_attendees, r.id AS room_id, r.name AS room_name,
	f.id AS floor_id, f.name AS floor_name, ${CLOSED_FOR_PLANNING_SQL} AS closed_for_planning,
	e.allow_activity_registration, e.allow_attendee_registration`;
const SLOT_FROM = `time_slots ts JOIN events e ON e.id = ts.event_id JOIN booths b ON b.id = ts.booth_id
	JOIN rooms r ON r.id = b.room_id JOIN floors f ON f.id = r.floor_id`;

const SCHEDULE_COLUMNS = `sa.id, sa.state, sa.time_slot_id, a.id AS activity_id, a.name AS activity_name,
	a.description AS activity_description, a.max_number_of_participants,
	(SELECT COUNT(*) FROM attendees at WHERE at.scheduled_activity_id = sa.id) AS attendees_count,
	(SELECT COUNT(*) FROM attendees at WHERE at.scheduled_activity_id = sa.id AND at.registered_by_id = ?)
		AS user_registered`;

function toPublicSchedule(row: Row, slot: Row): PublicScheduledActivity {
	const state = String(row.state) as ScheduledActivityState;
	return {
		id: String(row.id),
		activity_id: String(row.activity_id),
		activity_name: String(row.activity_name),
		activity_description: String(row.activity_description ?? ''),
		max_number_of_participants: toNullableNumber(row.max_number_of_participants),
		state,
		attendees_count: Number(row.attendees_count),
		// BR-019.
		can_be_registered_to:
			state === 'accepted' &&
			toBool(slot.allow_attendee_registration) &&
			toBool(slot.booth_allows_attendees),
		user_registered: Number(row.user_registered) > 0
	};
}

function toPublicSlot(row: Row, accepted: PublicScheduledActivity | null): PublicTimeSlot {
	const closed = toBool(row.closed_for_planning);
	return {
		id: String(row.id),
		starts_at: dbToApiDateTime(row.starts_at),
		ends_at: dbToApiDateTime(row.ends_at),
		booth_id: String(row.booth_id),
		booth_name: String(row.booth_name),
		room_id: String(row.room_id),
		room_name: String(row.room_name),
		floor_id: String(row.floor_id),
		floor_name: String(row.floor_name),
		closed_for_planning: closed,
		accepted_activity: accepted,
		can_submit_activity: !closed && toBool(row.allow_activity_registration)
	};
}

/** Accepted schedules of the given slots, by slot id. */
async function acceptedBySlot(
	db: SqlDriver,
	slots: Row[],
	userId: string | null
): Promise<Map<string, PublicScheduledActivity>> {
	const map = new Map<string, PublicScheduledActivity>();
	if (!slots.length) {
		return map;
	}
	const byId = new Map(slots.map((slot) => [String(slot.id), slot]));
	const rows = await db.query(
		`SELECT ${SCHEDULE_COLUMNS} FROM scheduled_activities sa JOIN activities a ON a.id = sa.activity_id
		WHERE sa.state = 'accepted' AND sa.time_slot_id IN (${slots.map(() => '?').join(', ')})
		ORDER BY sa.updated_at, sa.id`,
		[userId ?? '', ...slots.map((slot) => String(slot.id))]
	);
	for (const row of rows) {
		const slotId = String(row.time_slot_id);
		if (!map.has(slotId)) {
			map.set(slotId, toPublicSchedule(row, byId.get(slotId) as Row));
		}
	}
	return map;
}

/** PUB-004: event page data (BR-018, BR-020, BR-021). */
export async function getPublicEvent(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<PublicEventView> {
	const eventRow = await publishedEventWhere(db, 'e.slug = ?', args.string('slug'));
	const event = toSummary(eventRow);
	const venueRow = await db.get(
		`SELECT id, name, address1, address2, state, zip_code, city, country, latitude, longitude,
			map_image, map_width, map_height FROM venues WHERE id = ?`,
		[String(eventRow.venue_id)]
	);
	const venue = {
		...Object.fromEntries(
			['address1', 'address2', 'state', 'zip_code', 'city', 'country', 'latitude', 'longitude'].map(
				(key) => [key, toNullableString(venueRow?.[key] ?? null)]
			)
		),
		id: String(venueRow?.id),
		name: String(venueRow?.name),
		map_image: toNullableString(venueRow?.map_image ?? null),
		map_width: toNullableNumber(venueRow?.map_width ?? null),
		map_height: toNullableNumber(venueRow?.map_height ?? null)
	} as PublicVenue;

	// DB order of `EventRepository::findForPublicView` (booth, room, floor names), then a stable
	// sort by start date (BR-021).
	const slots = await db.query(
		`SELECT ${SLOT_COLUMNS} FROM ${SLOT_FROM} WHERE ts.event_id = ?
		ORDER BY ts.starts_at, b.name, r.name, f.name, ts.id`,
		[event.id]
	);
	const accepted = await acceptedBySlot(db, slots, ctx.user?.id ?? null);

	const days = eventDays(eventRow.starts_at as string, eventRow.ends_at as string).map((date) => {
		const floors: PublicEventView['days'][number]['floors'] = [];
		for (const row of slots) {
			const acceptedActivity = accepted.get(String(row.id)) ?? null;
			// BR-018 (`TimeSlot::canBeShownToPublic`).
			const shown =
				String(row.starts_at).slice(0, 10) === date &&
				(acceptedActivity !== null ||
					(toBool(row.is_open) && toBool(row.allow_activity_registration)));
			if (!shown) {
				continue;
			}
			let floor = floors.find((f) => f.id === String(row.floor_id));
			if (!floor) {
				floor = { id: String(row.floor_id), name: String(row.floor_name), rooms: [] };
				floors.push(floor);
			}
			let room = floor.rooms.find((r) => r.id === String(row.room_id));
			if (!room) {
				room = { id: String(row.room_id), name: String(row.room_name), time_slots: [] };
				floor.rooms.push(room);
			}
			room.time_slots.push(toPublicSlot(row, acceptedActivity));
		}
		return { date, floors };
	});
	return { event, venue, days };
}

async function loadPublicSlot(db: SqlDriver, timeSlotId: string, userId: string | null) {
	const row = await db.get(
		`SELECT ${SLOT_COLUMNS}, ts.event_id FROM ${SLOT_FROM} WHERE ts.id = ? AND e.is_published = 1`,
		[timeSlotId]
	);
	if (!row) {
		throw notFound();
	}
	const accepted = await acceptedBySlot(db, [row], userId);
	return {
		row,
		slot: toPublicSlot(row, accepted.get(String(row.id)) ?? null),
		event: toSummary(await publishedEventWhere(db, 'e.id = ?', String(row.event_id)))
	};
}

/** Activities selectable in a proposal (BR-036). Local targets: every activity (D-4). */
async function selectableActivities(ctx: CommandContext, db: SqlDriver): Promise<Ref[]> {
	if (!ctx.user) {
		return [];
	}
	const local = ctx.mode !== 'web';
	const rows = await db.query(
		`SELECT a.id, a.name FROM activities a
		${local ? '' : 'WHERE EXISTS (SELECT 1 FROM activity_creators ac WHERE ac.activity_id = a.id AND ac.user_id = ?)'}
		ORDER BY a.name COLLATE NOCASE, a.id`,
		local ? [] : [ctx.user.id]
	);
	return rows.map((row) => ({ id: String(row.id), name: String(row.name) }));
}

/** PUB-007 page data. */
export async function getPublicTimeSlot(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<PublicTimeSlotPage> {
	const { slot, event } = await loadPublicSlot(db, args.string('timeSlotId'), ctx.user?.id ?? null);
	return { time_slot: slot, event, my_activities: await selectableActivities(ctx, db) };
}

async function loadPublicSchedule(ctx: CommandContext, db: SqlDriver, scheduledActivityId: string) {
	const row = await db.get('SELECT time_slot_id FROM scheduled_activities WHERE id = ?', [
		scheduledActivityId
	]);
	if (!row) {
		throw notFound();
	}
	const userId = ctx.user?.id ?? null;
	const { row: slotRow, slot, event } = await loadPublicSlot(db, String(row.time_slot_id), userId);
	const scheduleRow = await db.get(
		`SELECT ${SCHEDULE_COLUMNS} FROM scheduled_activities sa JOIN activities a ON a.id = sa.activity_id
		WHERE sa.id = ?`,
		[userId ?? '', scheduledActivityId]
	);
	return { schedule: toPublicSchedule(scheduleRow as Row, slotRow), slot, event };
}

/**
 * PUB-006 page data. Only accepted schedules are public (F-18): proposals (`created`,
 * `pending_review`, `rejected`) answer `not_found`, like an unknown id.
 */
export async function getPublicScheduledActivity(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<PublicScheduledActivityPage> {
	const { schedule, slot, event } = await loadPublicSchedule(
		ctx,
		db,
		args.string('scheduledActivityId')
	);
	if (schedule.state !== 'accepted') {
		throw notFound();
	}
	return {
		scheduled_activity: schedule,
		time_slot: slot,
		event,
		already_registered: schedule.user_registered
	};
}

// ---------------------------------------------------------------------------------------------
// Submitter resolution (BR-030 with OQ-018/OQ-019/OQ-020)

export interface Submitter {
	/** Existing user id, or `null` when an account will be created for `email`. */
	userId: string | null;
	email: string;
	locale: string;
}

function readLocale(args: Args): string {
	const locale = args.string('locale', 'fr');
	return ['fr', 'en'].includes(locale) ? locale : 'fr';
}

/**
 * The person acting on a public form: the context user (logged in, or the local administrator),
 * otherwise the anonymous web visitor identified by `payload.email`.
 */
export async function resolveSubmitter(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args,
	payload: Args,
	violations: Violation[]
): Promise<Submitter | null> {
	const locale = readLocale(args);
	if (ctx.user) {
		return { userId: ctx.user.id, email: ctx.user.email, locale };
	}
	const email = (payload.optionalString('email') ?? '').trim();
	if (email === '') {
		violations.push({ field: 'email', message: 'validators.email_blank' });
		return null;
	}
	// BR-055: strict e-mail validation.
	if (!isValidEmail(email) || email.length > 255) {
		violations.push({ field: 'email', message: 'validators.email_invalid' });
		return null;
	}
	const existing = await db.get<{ password_set: number }>(
		'SELECT password_set FROM users WHERE email = ? COLLATE NOCASE',
		[email]
	);
	if (existing) {
		// OQ-018 (D-3): no silent attachment to an existing account. Q-07: an account that never
		// set its password cannot log in; the flag lets the form offer `resend_set_password_email`.
		violations.push(
			Number(existing.password_set) === 1
				? { field: 'email', message: 'validators.email_requires_login' }
				: {
						field: 'email',
						message: 'validators.email_requires_login',
						params: { password_not_set: 1 }
					}
		);
		return null;
	}
	return { userId: null, email, locale };
}

/**
 * At most `max` UTF-16 code units, without splitting a surrogate pair (same as Rust: F-20d).
 */
export function truncateUtf16(value: string, max: number): string {
	if (value.length <= max) {
		return value;
	}
	const cut = value.slice(0, max);
	const last = cut.charCodeAt(max - 1);
	return last >= 0xd800 && last <= 0xdbff ? cut.slice(0, -1) : cut;
}

/** BR-030 / OQ-019: creates the account of an unknown e-mail (inside the caller's transaction). */
export async function createSubmitterAccount(
	tx: SqlDriver,
	submitter: Submitter,
	now: Date
): Promise<AutoCreatedUser> {
	const base = truncateUtf16(submitter.email.replace(/@.*$/, ''), 170) || 'user';
	let username = base;
	for (
		let i = 1;
		await tx.get('SELECT id FROM users WHERE username = ? COLLATE NOCASE', [username]);
		i++
	) {
		username = `${base}-${i}`;
	}
	const id = newId();
	const timestamp = formatDbDateTime(now);
	// Q-07: no password yet (`password_set = 0`, empty `password`): the verification e-mail lets
	// the owner confirm the address and choose a password in one step.
	await tx.run(
		`INSERT INTO users (id, username, email, roles, password, password_set, email_confirmed_at,
			locale, created_at, updated_at)
		VALUES (?, ?, ?, '[]', '', 0, NULL, ?, ?, ?)`,
		[id, username, submitter.email, submitter.locale, timestamp, timestamp]
	);
	return { id, username, email: submitter.email, locale: submitter.locale };
}

export async function notifyCreated(
	ctx: CommandContext,
	db: SqlDriver,
	user: AutoCreatedUser | null
) {
	if (user && ctx.services?.onUserAutoCreated) {
		await ctx.services.onUserAutoCreated(db, user);
	}
}

// ---------------------------------------------------------------------------------------------
// PUB-007: propose an activity on a slot

export async function submitActivityToSlot(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<ScheduledActivity> {
	const timeSlotId = args.string('timeSlotId');
	const payload = args.object('payload');
	const { slot } = await loadPublicSlot(db, timeSlotId, ctx.user?.id ?? null);
	// BR-017 + OQ-026.
	if (!slot.can_submit_activity) {
		throw conflict('event.error.cannot_submit_activity_to_slot');
	}

	const violations: Violation[] = [];
	const submitter = await resolveSubmitter(ctx, db, args, payload, violations);

	const newActivityArgs = payload.optionalObject('new_activity');
	let newActivity: { name: string; description: string; max: number | null } | null = null;
	let activityId: string | null = null;
	if (newActivityArgs) {
		// BR-034: a new activity wins over a selected one.
		newActivity = withPrefix('new_activity.', violations, (local) => ({
			name: requiredText(newActivityArgs, 'name', local),
			description: (newActivityArgs.optionalString('description') ?? '').trim(),
			max: optionalPositiveInteger(newActivityArgs, 'max_number_of_participants', local)
		}));
	} else {
		activityId = optionalId(payload, 'activity_id');
		if (activityId === null) {
			violations.push({ field: 'activity_id', message: 'validators.activity_required' });
		} else if (!(await selectableActivities(ctx, db)).some((a) => a.id === activityId)) {
			violations.push({ field: 'activity_id', message: 'validators.not_found' });
		} else if (
			submitter?.userId &&
			(await db.get(
				`SELECT id FROM scheduled_activities WHERE submitted_by_id = ? AND activity_id = ?
				AND time_slot_id = ?`,
				[submitter.userId, activityId, timeSlotId]
			))
		) {
			// BR-033 (any state).
			violations.push({ field: '', message: 'event.error.already_submitted_activity' });
		}
	}
	collectViolations(violations);
	const who = submitter as Submitter;

	const created = await db.transaction(async (tx) => {
		const account = who.userId ? null : await createSubmitterAccount(tx, who, ctx.now());
		const userId = who.userId ?? (account as AutoCreatedUser).id;
		const finalActivityId = newActivity
			? await insertActivity(
					tx,
					{
						name: newActivity.name,
						description: newActivity.description,
						max_number_of_participants: newActivity.max,
						needed_equipment: {},
						// BR-035: the submitter owns the new activity.
						creator_ids: [userId]
					},
					ctx.now()
				)
			: (activityId as string);
		const scheduleId = await insertScheduledActivity(
			tx,
			finalActivityId,
			timeSlotId,
			userId,
			ctx.now()
		);
		return { account, scheduleId };
	});
	await notifyCreated(ctx, db, created.account);
	return findScheduledActivity(db, created.scheduleId);
}

// ---------------------------------------------------------------------------------------------
// PUB-006: register as attendee

export async function registerAttendee(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Attendee> {
	const scheduledActivityId = args.string('scheduledActivityId');
	const payload = args.object('payload');
	const { schedule } = await loadPublicSchedule(ctx, db, scheduledActivityId);
	if (!schedule.can_be_registered_to) {
		throw conflict('event.error.cannot_register_to_activity');
	}
	// BR-031 (QUIRKS-1 Q-03): a dedicated error code, before the form validation.
	if (schedule.user_registered) {
		throw new BackendError('already_registered', 'event.error.already_registered_to_activity');
	}
	const violations: Violation[] = [];
	const submitter = await resolveSubmitter(ctx, db, args, payload, violations);
	const name = requiredText(payload, 'name', violations);
	const numberOfAttendees = integerAtLeast(payload, 'number_of_attendees', 1, violations, 1);
	collectViolations(violations);
	const who = submitter as Submitter;

	const created = await db.transaction(async (tx) => {
		const account = who.userId ? null : await createSubmitterAccount(tx, who, ctx.now());
		const id = newId();
		await tx.run(
			`INSERT INTO attendees (id, name, number_of_attendees, scheduled_activity_id, registered_by_id)
			VALUES (?, ?, ?, ?, ?)`,
			[
				id,
				name,
				numberOfAttendees,
				scheduledActivityId,
				who.userId ?? (account as AutoCreatedUser).id
			]
		);
		return { account, id };
	});
	await notifyCreated(ctx, db, created.account);
	const row = await db.get(
		`SELECT ${ATTENDEE_COLUMNS} FROM attendees at JOIN users u ON u.id = at.registered_by_id WHERE at.id = ?`,
		[created.id]
	);
	return toAttendee(row as Row);
}

export const publicCommands = {
	list_public_events: { access: 'public', handler: listPublicEvents },
	get_public_event: { access: 'public', handler: getPublicEvent },
	get_public_time_slot: { access: 'public', handler: getPublicTimeSlot },
	get_public_scheduled_activity: { access: 'public', handler: getPublicScheduledActivity },
	submit_activity_to_slot: { access: 'public', handler: submitActivityToSlot },
	register_attendee: { access: 'public', handler: registerAttendee }
} as const;
