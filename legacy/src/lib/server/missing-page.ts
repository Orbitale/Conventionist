import { executeCommand } from '#lib/backend/commands/index.ts';
import type { CurrentUser } from '#lib/types.ts';
import type { SqlDriver } from '#lib/backend/driver.ts';
import { toBackendError } from '#lib/backend/errors.ts';
import { serverCommands } from './commands/index.ts';

/**
 * QUIRKS-1 Q-04 (web target): pages whose URL names an entity that does not exist must answer
 * HTTP 404, not 200 (soft 404). The pages still load their data in the browser (the SPA shows its
 * "not found" state); `hooks.server.ts` only changes the status of the server-rendered answer when
 * this function says the entity is missing.
 *
 * Checked paths (same visibility rules as the commands the pages call):
 * - `/event/{slug}`, `/evenement/{slug}`: a published event with this slug (`get_public_event`);
 * - `/register/slot/{id}`, `/inscription/creneau/{id}`: a time slot of a published event
 *   (`get_public_time_slot`);
 * - `/register/activity/{id}`, `/inscription/activite/{id}`: an accepted scheduled activity of a
 *   published event (`get_public_scheduled_activity`, F-18);
 * - back office, **logged-in users only** (anonymous visitors are sent to the login page by the
 *   server): `/{locale}/admin/{crud}/view/{id}` and `/{locale}/admin/{crud}/edit/{id}` for
 *   every crud (SvelteAdmin routes, docs/SVELTEADMIN.md §4), and
 *   `/{locale}/admin/calendar/{eventId}`: a row with this id (whoever owns it; permissions are the
 *   commands' business). The URLs of the earlier admin (`/{crud}/{id}[/edit]`) redirect first.
 *
 * REVIEW-SVELTEADMIN SA-03: a back-office page of an entity that exists but that the user may not
 * see (the `get_*` command of the page answers `forbidden`) answers HTTP 403 (`entityPageStatus`).
 */
const PUBLIC_PAGES: { pattern: RegExp; sql: string }[] = [
	{
		pattern: /^\/(?:event|evenement)\/([^/]+)\/?$/,
		sql: 'SELECT 1 FROM events WHERE slug = ? AND is_published = 1'
	},
	{
		pattern: /^\/(?:register\/slot|inscription\/creneau)\/([^/]+)\/?$/,
		sql: `SELECT 1 FROM time_slots ts JOIN events e ON e.id = ts.event_id
			WHERE ts.id = ? AND e.is_published = 1`
	},
	{
		pattern: /^\/(?:register\/activity|inscription\/activite)\/([^/]+)\/?$/,
		sql: `SELECT 1 FROM scheduled_activities sa JOIN time_slots ts ON ts.id = sa.time_slot_id
			JOIN events e ON e.id = ts.event_id
			WHERE sa.id = ? AND sa.state = 'accepted' AND e.is_published = 1`
	}
];

/** Admin URL section → table. */
const ADMIN_TABLES: Record<string, string> = {
	venues: 'venues',
	floors: 'floors',
	rooms: 'rooms',
	booths: 'booths',
	events: 'events',
	'time-slots': 'time_slots',
	activities: 'activities',
	'scheduled-activities': 'scheduled_activities',
	users: 'users'
};

/** Admin URL section → the `get_*` command of its view/edit pages, and its id parameter. */
const ADMIN_GET: Record<string, [command: string, idParam: string]> = {
	venues: ['get_venue', 'venueId'],
	floors: ['get_floor', 'floorId'],
	rooms: ['get_room', 'roomId'],
	booths: ['get_booth', 'boothId'],
	events: ['get_event', 'eventId'],
	'time-slots': ['get_time_slot', 'timeSlotId'],
	activities: ['get_activity', 'activityId'],
	'scheduled-activities': ['get_scheduled_activity', 'scheduledActivityId'],
	users: ['get_user', 'userId']
};

/** `/{locale}/admin/{crud}/view|edit/{id}`. */
const ADMIN_PAGE = /^\/(?:fr|en)\/admin\/([a-z-]+)\/(view|edit)\/([^/]+)\/?$/;
const ADMIN_CALENDAR = /^\/(?:fr|en)\/admin\/calendar\/([^/]+)\/?$/;

function decode(segment: string): string | null {
	try {
		return decodeURIComponent(segment);
	} catch {
		return null;
	}
}

/** Cheap check (no database): `pathname` is one of the entity pages listed above. */
export function isEntityPagePath(pathname: string): boolean {
	return (
		PUBLIC_PAGES.some(({ pattern }) => pattern.test(pathname)) ||
		ADMIN_PAGE.test(pathname) ||
		ADMIN_CALENDAR.test(pathname)
	);
}

/**
 * HTTP status of an entity page: 404 when its entity does not exist, 403 when the user may not
 * see it (back office, SA-03), 200 otherwise (or when the URL is not an entity page).
 */
export async function entityPageStatus(
	db: SqlDriver,
	url: { pathname: string; searchParams: URLSearchParams },
	user: CurrentUser | null
): Promise<200 | 403 | 404> {
	if (await isMissingEntityPage(db, url, !!user)) {
		return 404;
	}
	if (!user) {
		return 200;
	}
	let call: [string, Record<string, string>] | null = null;
	const calendar = ADMIN_CALENDAR.exec(url.pathname);
	const admin = ADMIN_PAGE.exec(url.pathname);
	if (calendar) {
		call = ['get_calendar_data', { eventId: decode(calendar[1]) ?? '' }];
	} else if (admin && Object.hasOwn(ADMIN_GET, admin[1])) {
		const [command, idParam] = ADMIN_GET[admin[1]];
		call = [command, { [idParam]: decode(admin[3]) ?? '' }];
	}
	if (!call) {
		return 200;
	}
	try {
		await executeCommand(
			call[0],
			call[1],
			{ user, mode: 'web', now: () => new Date() },
			db,
			serverCommands
		);
		return 200;
	} catch (error) {
		const code = toBackendError(error).code;
		return code === 'forbidden' ? 403 : code === 'not_found' ? 404 : 200;
	}
}

/** `true` when the URL is an entity page whose entity does not exist (→ HTTP 404). */
export async function isMissingEntityPage(
	db: SqlDriver,
	url: { pathname: string; searchParams: URLSearchParams },
	loggedIn: boolean
): Promise<boolean> {
	const pathname = url.pathname;
	for (const { pattern, sql } of PUBLIC_PAGES) {
		const match = pattern.exec(pathname);
		if (match) {
			const key = decode(match[1]);
			return key === null || !(await db.get(sql, [key]));
		}
	}
	if (!loggedIn) {
		return false;
	}
	const calendar = ADMIN_CALENDAR.exec(pathname);
	if (calendar) {
		const id = decode(calendar[1]);
		return id === null || !(await db.get('SELECT 1 FROM events WHERE id = ?', [id]));
	}
	const admin = ADMIN_PAGE.exec(pathname);
	if (admin) {
		const table = Object.hasOwn(ADMIN_TABLES, admin[1]) ? ADMIN_TABLES[admin[1]] : undefined;
		if (!table) {
			return false;
		}
		const id = decode(admin[3]);
		return !id || !(await db.get(`SELECT 1 FROM ${table} WHERE id = ?`, [id]));
	}
	return false;
}
