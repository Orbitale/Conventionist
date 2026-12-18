/**
 * Event commands (ADM-003). Legacy: `src/Entity/Event.php`, `EventCrudController.php`,
 * `EventRepository.php`, `EventVoter.php`.
 * - Slug (BR-005) generated on create, unique, not changed on update (stable public URLs).
 * - `is_published` is editable (OQ-010, D-3); unpublished events are hidden from public pages.
 * - Creators: a non-admin author is always kept (BR-024, OQ-007).
 * - The venue must be visible to the user (OQ-004). It cannot change once the event has time
 *   slots (their booths belong to the venue).
 */
import type { Event, EventSort, Paginated, Ref, Violation } from '#lib/types.ts';
import type { Args } from '../args.ts';
import {
	creatorIds,
	loadCreators,
	loadCreatorsOf,
	ownedBy,
	paginate,
	replaceCreators,
	resolveCreatorIds
} from '../common.ts';
import type { CommandContext } from '../context.ts';
import type { Row, SqlDriver, SqlValue } from '../driver.ts';
import { hasDependents, notFound, validationFailed } from '../errors.ts';
import { readListParams } from '../list.ts';
import { denyUnlessGranted, isAdmin, ownerScope, requireUser } from '../permissions.ts';
import { slugify, uniqueSlug } from '../slug.ts';
import {
	dbToApiDateTime,
	formatDbDateTime,
	fromBool,
	newId,
	splitIds,
	toBool,
	toNullableString
} from '../sql.ts';
import {
	collectViolations,
	nullableText,
	requiredDateTime,
	requiredId,
	requiredText,
	validateDateRange,
	validateEmail
} from '../validation.ts';

const EVENT_SORTS: Record<EventSort, string> = {
	name: 'e.name COLLATE NOCASE',
	starts_at: 'e.starts_at',
	ends_at: 'e.ends_at',
	created_at: 'e.created_at'
};

const NULLABLE_TEXTS = ['locale', 'url', 'contact_name', 'contact_email', 'contact_phone'] as const;
const FLAGS = [
	'is_online_event',
	'allow_activity_registration',
	'allow_attendee_registration',
	'is_published',
	'allow_volunteer_registration'
] as const;
/** BR-051 defaults when a flag is omitted. */
const FLAG_DEFAULTS: Record<(typeof FLAGS)[number], boolean> = {
	is_online_event: false,
	allow_activity_registration: true,
	allow_attendee_registration: true,
	is_published: false,
	// V-01 (docs/VOLUNTEERS.md C.1): closed unless explicitly opened.
	allow_volunteer_registration: false
};

const COLUMNS = `e.id, e.name, e.slug, e.description, ${FLAGS.map((f) => `e.${f}`).join(', ')},
	${NULLABLE_TEXTS.map((f) => `e.${f}`).join(', ')}, e.starts_at, e.ends_at, e.venue_id,
	v.name AS venue_name, e.created_at, e.updated_at,
	(SELECT GROUP_CONCAT(ec.user_id) FROM event_creators ec WHERE ec.event_id = e.id) AS creator_ids`;
const FROM = 'events e JOIN venues v ON v.id = e.venue_id';

function toEvent(row: Row, creators: Ref[]): Event {
	return {
		id: String(row.id),
		name: String(row.name),
		slug: String(row.slug),
		description: String(row.description ?? ''),
		is_online_event: toBool(row.is_online_event),
		allow_activity_registration: toBool(row.allow_activity_registration),
		allow_attendee_registration: toBool(row.allow_attendee_registration),
		is_published: toBool(row.is_published),
		allow_volunteer_registration: toBool(row.allow_volunteer_registration),
		locale: toNullableString(row.locale),
		url: toNullableString(row.url),
		contact_name: toNullableString(row.contact_name),
		contact_email: toNullableString(row.contact_email),
		contact_phone: toNullableString(row.contact_phone),
		starts_at: dbToApiDateTime(row.starts_at),
		ends_at: dbToApiDateTime(row.ends_at),
		venue_id: String(row.venue_id),
		venue_name: String(row.venue_name),
		creator_ids: splitIds(row.creator_ids),
		creators,
		created_at: dbToApiDateTime(row.created_at),
		updated_at: dbToApiDateTime(row.updated_at)
	};
}

export async function findEvent(db: SqlDriver, id: string): Promise<Event> {
	const row = await db.get(`SELECT ${COLUMNS} FROM ${FROM} WHERE e.id = ?`, [id]);
	if (!row) {
		throw notFound();
	}
	return toEvent(row, await loadCreators(db, 'event_creators', id));
}

export async function listEvents(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args
): Promise<Paginated<Event>> {
	const user = requireUser(ctx);
	const list = readListParams(args, Object.keys(EVENT_SORTS) as EventSort[], {
		sort: 'starts_at',
		direction: 'desc'
	});
	const where: string[] = [];
	const params: SqlValue[] = [];
	const scope = ownerScope(user);
	if (scope) {
		where.push(ownedBy('event_creators', 'e.id'));
		params.push(scope);
	}
	const page = await paginate(
		db,
		list,
		{
			select: COLUMNS,
			from: FROM,
			where,
			params,
			sorts: EVENT_SORTS,
			tieBreaker: 'e.id',
			searchColumns: ['e.name', 'e.slug', 'v.name']
		},
		(row) => toEvent(row, [])
	);
	// Q-14: lists carry the creators' names too (one query for the page).
	const creators = await loadCreatorsOf(
		db,
		'event_creators',
		page.items.map((item) => item.id)
	);
	return {
		...page,
		items: page.items.map((item) => ({ ...item, creators: creators.get(item.id) ?? [] }))
	};
}

export async function getEvent(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Event> {
	requireUser(ctx);
	const event = await findEvent(db, args.string('eventId'));
	denyUnlessGranted(ctx, 'event.view', event);
	return event;
}

interface EventData {
	name: string;
	description: string;
	venue_id: string;
	starts_at: string;
	ends_at: string;
	flags: Record<(typeof FLAGS)[number], boolean>;
	texts: Record<(typeof NULLABLE_TEXTS)[number], string | null>;
	creator_ids: string[];
}

async function readEventPayload(
	ctx: CommandContext,
	db: SqlDriver,
	args: Args,
	currentVenueId: string | null = null
): Promise<EventData> {
	const user = requireUser(ctx);
	const payload = args.object('payload');
	const violations: Violation[] = [];
	const name = requiredText(payload, 'name', violations);
	const description = (payload.optionalString('description') ?? '').trim();
	const venue_id = requiredId(payload, 'venue_id', violations);
	const starts_at = requiredDateTime(payload, 'starts_at', violations);
	const ends_at = requiredDateTime(payload, 'ends_at', violations);
	validateDateRange(starts_at, ends_at, violations);
	const flags = Object.fromEntries(
		FLAGS.map((flag) => [flag, payload.boolean(flag, FLAG_DEFAULTS[flag])])
	) as EventData['flags'];
	const texts = Object.fromEntries(
		NULLABLE_TEXTS.map((field) => [field, nullableText(payload, field, violations)])
	) as EventData['texts'];
	validateEmail('contact_email', texts.contact_email, violations);
	// `Assert\Locale`, restricted to the application locales.
	if (texts.locale !== null && !['fr', 'en'].includes(texts.locale)) {
		violations.push({ field: 'locale', message: 'validators.locale_invalid' });
	}
	if (venue_id && !(await db.get('SELECT id FROM venues WHERE id = ?', [venue_id]))) {
		violations.push({ field: 'venue_id', message: 'validators.not_found' });
	}
	const creator_ids = await resolveCreatorIds(
		db,
		user,
		payload.stringList('creator_ids', []),
		violations
	);
	collectViolations(violations);
	// OQ-004: only venues the user can see can host their events (checked when it is chosen, so an
	// event owner can still edit an event hosted in a venue they do not own).
	if (venue_id !== currentVenueId) {
		denyUnlessGranted(ctx, 'venue.view', {
			creator_ids: await creatorIds(db, 'venue_creators', venue_id)
		});
	}
	return {
		name,
		description,
		venue_id,
		starts_at: starts_at as string,
		ends_at: ends_at as string,
		flags,
		texts,
		creator_ids
	};
}

function eventValues(data: EventData): SqlValue[] {
	return [
		data.name,
		data.description,
		...FLAGS.map((flag) => fromBool(data.flags[flag])),
		...NULLABLE_TEXTS.map((field) => data.texts[field]),
		data.starts_at,
		data.ends_at,
		data.venue_id
	];
}

const WRITE_COLUMNS = [
	'name',
	'description',
	...FLAGS,
	...NULLABLE_TEXTS,
	'starts_at',
	'ends_at',
	'venue_id'
];

export async function createEvent(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Event> {
	denyUnlessGranted(ctx, 'event.create');
	const data = await readEventPayload(ctx, db, args);
	const id = newId();
	const now = formatDbDateTime(ctx.now());
	await db.transaction(async (tx) => {
		const slug = await uniqueSlug(
			slugify(data.name),
			async (candidate) => !!(await tx.get('SELECT id FROM events WHERE slug = ?', [candidate]))
		);
		await tx.run(
			`INSERT INTO events (id, slug, ${WRITE_COLUMNS.join(', ')}, created_at, updated_at)
			VALUES (?, ?, ${WRITE_COLUMNS.map(() => '?').join(', ')}, ?, ?)`,
			[id, slug, ...eventValues(data), now, now]
		);
		await replaceCreators(tx, 'event_creators', id, data.creator_ids);
	});
	return findEvent(db, id);
}

export async function updateEvent(ctx: CommandContext, db: SqlDriver, args: Args): Promise<Event> {
	requireUser(ctx);
	const event = await findEvent(db, args.string('eventId'));
	denyUnlessGranted(ctx, 'event.edit', event);
	const data = await readEventPayload(ctx, db, args, event.venue_id);
	if (data.venue_id !== event.venue_id) {
		const slots = await db.get<{ n: number }>(
			'SELECT COUNT(*) AS n FROM time_slots WHERE event_id = ?',
			[event.id]
		);
		if (Number(slots?.n) > 0) {
			throw validationFailed([{ field: 'venue_id', message: 'validators.cannot_change' }]);
		}
	}
	await db.transaction(async (tx) => {
		// BR-005 (SPEC D-5): like the legacy Gedmo `updatable` slug, a new name gives a new slug, unique
		// among the other events (the event's own slug does not count as taken).
		const slug =
			data.name === event.name
				? event.slug
				: await uniqueSlug(
						slugify(data.name),
						async (candidate) =>
							!!(await tx.get('SELECT id FROM events WHERE slug = ? AND id <> ?', [
								candidate,
								event.id
							]))
					);
		await tx.run(
			`UPDATE events SET slug = ?, ${WRITE_COLUMNS.map((c) => `${c} = ?`).join(', ')}, updated_at = ? WHERE id = ?`,
			[slug, ...eventValues(data), formatDbDateTime(ctx.now()), event.id]
		);
		await replaceCreators(tx, 'event_creators', event.id, data.creator_ids);
	});
	return findEvent(db, event.id);
}

export async function deleteEvent(ctx: CommandContext, db: SqlDriver, args: Args): Promise<null> {
	requireUser(ctx);
	const event = await findEvent(db, args.string('eventId'));
	denyUnlessGranted(ctx, 'event.delete', event);
	const counts = await db.get<{ slots: number; teams: number; volunteers: number }>(
		`SELECT (SELECT COUNT(*) FROM time_slots WHERE event_id = ?) AS slots,
			(SELECT COUNT(*) FROM volunteer_teams WHERE event_id = ?) AS teams,
			(SELECT COUNT(*) FROM volunteers WHERE event_id = ?) AS volunteers`,
		[event.id, event.id, event.id]
	);
	// Q-23 order: time slots, then the volunteer module (docs/VOLUNTEERS.md C.1).
	const blocking = [
		{ kind: 'time_slot' as const, count: Number(counts?.slots ?? 0) },
		{ kind: 'volunteer_team' as const, count: Number(counts?.teams ?? 0) },
		{ kind: 'volunteer' as const, count: Number(counts?.volunteers ?? 0) }
	];
	if (blocking.some((blocker) => blocker.count > 0)) {
		throw hasDependents(blocking);
	}
	await db.run('DELETE FROM events WHERE id = ?', [event.id]);
	return null;
}

/** BR-022: `starts_at ≥ yesterday 00:00` (local clock). */
export function upcomingThreshold(now: Date): string {
	return formatDbDateTime(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1));
}

/** Upcoming events the user manages (admin: all), sorted by start date (ADM-015). */
export async function upcomingEvents(ctx: CommandContext, db: SqlDriver): Promise<Ref[]> {
	const user = requireUser(ctx);
	const scoped = !isAdmin(user);
	const rows = await db.query(
		`SELECT e.id, e.name FROM events e WHERE e.starts_at >= ?
		${scoped ? `AND ${ownedBy('event_creators', 'e.id')}` : ''}
		ORDER BY e.starts_at, e.name COLLATE NOCASE, e.id`,
		scoped ? [upcomingThreshold(ctx.now()), user.id] : [upcomingThreshold(ctx.now())]
	);
	return rows.map((row) => ({ id: String(row.id), name: String(row.name) }));
}

export async function listUpcomingEvents(ctx: CommandContext, db: SqlDriver): Promise<Ref[]> {
	return upcomingEvents(ctx, db);
}

export const eventCommands = {
	list_events: { access: 'user', handler: listEvents },
	get_event: { access: 'user', handler: getEvent },
	create_event: { access: 'user', handler: createEvent },
	update_event: { access: 'user', handler: updateEvent },
	delete_event: { access: 'admin', handler: deleteEvent },
	list_upcoming_events: { access: 'user', handler: listUpcomingEvents }
} as const;
