/**
 * Types shared by the UI and the three backends. They mirror `src-tauri/src/models.rs` field by
 * field (serde `snake_case`) and the tables of `database/migrations/*.sql`.
 *
 * Conventions:
 * - ids are UUID strings;
 * - datetimes are `DateTimeString`s: local wall-clock time `YYYY-MM-DDTHH:mm:ss`, no timezone
 *   (stored as `YYYY-MM-DD HH:MM:SS` in SQLite, converted by the backends);
 * - booleans are real booleans (INTEGER 0/1 in SQLite);
 * - JSON columns are decoded (`roles: string[]`, `Equipment`).
 */

export type Id = string;

/** `YYYY-MM-DDTHH:mm:ss`, local wall-clock time without timezone. */
export type DateTimeString = string;

/** Free-form equipment list: name → quantity (legacy `AssociativeArrayType`). */
export type Equipment = Record<string, number>;

// ---------------------------------------------------------------------------------------------
// Generic shapes

export type SortDirection = 'asc' | 'desc';

/** Common parameters of every `list_*` command. */
export interface ListParams<S extends string = string> {
	page?: number;
	perPage?: number;
	sort?: S;
	direction?: SortDirection;
	search?: string;
}

export interface Paginated<T> {
	items: T[];
	total: number;
	page: number;
	per_page: number;
}

/** A `{ id, name }` pair, used for select options and nested relations. */
export interface Ref {
	id: Id;
	name: string;
}

export interface Violation {
	/** Field path in the payload (`name`, `contact_email`, `payload.starts_at`...). */
	field: string;
	/** i18n key (`validators.name_blank`). */
	message: string;
	/** i18n interpolation parameters. */
	params?: Record<string, string | number>;
}

export type ErrorCode =
	| 'not_found'
	| 'validation_failed'
	| 'forbidden'
	| 'unauthenticated'
	| 'conflict'
	| 'invalid_params'
	| 'unknown_command'
	/** `register_attendee`: the current user is already registered (BR-031, QUIRKS-1 Q-03), HTTP 409. */
	| 'already_registered'
	/** Web endpoint only (rate limiting, HTTP 429); never produced by a command or by Rust. */
	| 'too_many_requests'
	| 'internal';

/** Error shape returned by every backend (Rust rejects `invoke()` with this object). */
export interface BackendErrorPayload {
	code: ErrorCode;
	/** i18n key when possible (`errors.not_found`), plain text otherwise. */
	message: string;
	violations?: Violation[];
	/** `conflict` `errors.delete_has_dependents` of the `delete_*` commands: what blocks (Q-23). */
	blocking?: DeleteBlocker[];
}

/** Kinds of children that can block a deletion (`DeleteBlocker.kind`). */
export type DependentKind =
	| 'floor'
	| 'room'
	| 'booth'
	| 'event'
	| 'time_slot'
	| 'scheduled_activity'
	// Volunteer management (docs/VOLUNTEERS.md BR-V-16, C.1).
	| 'volunteer_team'
	| 'volunteer'
	| 'volunteer_post'
	| 'volunteer_shift'
	| 'volunteer_assignment';

/** One kind of children that prevents a `delete_*` (QUIRKS-1 Q-23), with how many there are. */
export interface DeleteBlocker {
	kind: DependentKind;
	count: number;
}

/** Entities of the back-office lists that support batch delete (`delete_many`, ADM-023). */
export const DELETABLE_ENTITIES = [
	'venue',
	'floor',
	'room',
	'booth',
	'event',
	'time_slot',
	'activity'
] as const;
export type DeletableEntity = (typeof DELETABLE_ENTITIES)[number];

/** An item `delete_many` did not delete, with the error its single `delete_*` command gave. */
export interface DeleteManyRefusal {
	id: Id;
	code: ErrorCode;
	/** i18n key (`errors.delete_has_dependents`, `errors.not_found`...). */
	message: string;
	/** Children that block the deletion (`conflict` only; `[]` for other codes). */
	blocking: DeleteBlocker[];
}

/** Result of `delete_many`: ids deleted and ids refused, each in request order. */
export interface DeleteManyResult {
	deleted: Id[];
	refused: DeleteManyRefusal[];
}

// ---------------------------------------------------------------------------------------------
// Users & auth

export type Role = 'ROLE_USER' | 'ROLE_ADMIN';

/**
 * The single password rule (QUIRKS-1 Q-08, PO decision), applied by `register`, `reset_password`,
 * `verify_email` (set-password mode) and `create_user`: at least `min_length` and at most
 * `max_length` UTF-16 code units, and a Symfony `PasswordStrength` score ≥ `min_strength`
 * (0 very weak .. 4 very strong; 2 = medium). Every broken rule is reported at once.
 */
export const PASSWORD_RULES = { min_length: 12, max_length: 4096, min_strength: 2 } as const;

/** `check_email_verification`: what the verification link page must ask for (Q-07). */
export interface EmailVerificationInfo {
	/**
	 * `true`: account created by a public form (or by an admin without password) whose password was
	 * never set → ask for a new password (`verify_email` with `newPassword`). `false`: ask for the
	 * username/e-mail and current password (AUTH-008, SPEC D-5).
	 */
	needs_password: boolean;
	username: string;
}

export interface User {
	id: Id;
	username: string;
	email: string;
	/** Always contains `ROLE_USER` (legacy `User::getRoles()`). */
	roles: Role[];
	email_confirmed: boolean;
	/** `false` for accounts that never chose a password (auto-created by a public form, Q-07). */
	password_set: boolean;
	timezone: string;
	locale: string;
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

/** The authenticated user, as resolved in the command context (`current_user`). */
export interface CurrentUser {
	id: Id;
	username: string;
	email: string;
	roles: Role[];
	locale: string;
	timezone: string;
	is_admin: boolean;
}

export type UserSort = 'username' | 'email' | 'created_at';

/** `update_user`: username and e-mail are read-only on edit (ADM-020). */
export interface UserUpdatePayload {
	email_confirmed: boolean;
	/** Roles to add; roles are never removed from the UI (BR-025). */
	roles: Role[];
}

export interface UserPayload {
	username: string;
	email: string;
	/** Create only: empty → no password (`password_set: false`) + reset e-mail (Q-07, OQ-022). */
	password?: string;
	roles: Role[];
	email_confirmed?: boolean;
	locale?: string;
	timezone?: string;
}

// ---------------------------------------------------------------------------------------------
// Venues (venue → floors → rooms → booths)

export interface Address {
	address1: string | null;
	address2: string | null;
	state: string | null;
	zip_code: string | null;
	city: string | null;
	country: string | null;
	latitude: string | null;
	longitude: string | null;
}

export interface Contact {
	contact_name: string | null;
	contact_email: string | null;
	contact_phone: string | null;
}

export interface MapImage {
	/** Data URL (`data:image/png;base64,...`) or null. */
	map_image: string | null;
	map_width: number | null;
	map_height: number | null;
	map_mime_type: string | null;
}

/** Row of `list_venues`: no map image data (too heavy for lists). */
export interface VenueListItem extends Address, Contact {
	id: Id;
	name: string;
	has_map: boolean;
	floors_count: number;
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

export interface Venue extends Address, Contact, MapImage {
	id: Id;
	name: string;
	creator_ids: Id[];
	/** Creators with `name = "username (email)"` (BR-050), sorted by username. */
	creators: Ref[];
	floors: Ref[];
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

export interface VenuePayload extends Address, Contact {
	name: string;
	/**
	 * Data URL of a JPEG/PNG/GIF image (≤ 5 MB), `null` to remove the map. Omit the key on update to
	 * keep the current map (avoids re-sending a large data URL on every edit).
	 */
	map_image?: string | null;
	/** Pixel size of `map_image`, measured by the client. Required with a map image. */
	map_width?: number | null;
	map_height?: number | null;
	/**
	 * Users allowed to manage the venue (OQ-003). Omit on update to keep the current creators.
	 * A non-admin author is always kept/added (BR-024, OQ-007).
	 */
	creator_ids?: Id[];
	/**
	 * Nested editing of the whole layout (ADM-004, BR-039). Omit to leave the floors untouched.
	 * When given, it is the complete list: items with an `id` are updated, items without are
	 * created, existing floors (with their rooms and booths) that are absent are deleted, unless
	 * a time slot references one of their booths: then they are kept and reported in the
	 * result's `kept` (QUIRKS-1 Q-13).
	 */
	floors?: NestedFloorPayload[];
}

/**
 * A nested item the save did NOT delete although the payload removed it (QUIRKS-1 Q-13): it (or
 * one of its booths) is used by time slots, so it is kept with its whole subtree.
 */
export interface KeptLayoutItem {
	kind: 'floor' | 'room' | 'booth';
	id: Id;
	/** `name` of the item (floor, room or booth name). */
	name: string;
	/** BR-050 style: `"<venue> - <floor>"`, `"<venue> - <floor> - <room>"`, booth label. */
	label: string;
	reason: 'used_by_time_slots';
	/** Number of time slots using the item's booths. */
	time_slots_count: number;
}

/** Result of `create_*`/`update_*` of venues, floors and rooms (nested layout editing, Q-13). */
export type LayoutSaveResult<T> = T & { kept: KeptLayoutItem[] };

/** A booth inside a nested venue/floor/room form. */
export interface NestedBoothPayload {
	id?: Id | null;
	name: string;
	max_number_of_participants: number | null;
	available_equipment: Equipment;
	allow_attendee_registration?: boolean;
}

/** A room inside a nested venue/floor form. `booths` omitted = untouched. */
export interface NestedRoomPayload {
	id?: Id | null;
	name: string;
	booths?: NestedBoothPayload[];
}

/** A floor inside a nested venue form. `rooms` omitted = untouched. */
export interface NestedFloorPayload {
	id?: Id | null;
	name: string;
	rooms?: NestedRoomPayload[];
}

export type VenueSort = 'name' | 'city' | 'created_at' | 'updated_at';

export interface Floor {
	id: Id;
	name: string;
	venue_id: Id;
	venue_name: string;
	rooms: Ref[];
}

export interface FloorPayload {
	name: string;
	venue_id: Id;
	/** Nested rooms (and booths), same semantics as `VenuePayload.floors` (ADM-007). */
	rooms?: NestedRoomPayload[];
}

export type FloorSort = 'name' | 'venue_name';
export type RoomSort = 'name' | 'floor_name' | 'venue_name';
export type BoothSort = 'name' | 'room_name' | 'max_number_of_participants';

export interface Room {
	id: Id;
	name: string;
	floor_id: Id;
	floor_name: string;
	venue_id: Id;
	venue_name: string;
	booths: Ref[];
}

export interface RoomPayload {
	name: string;
	floor_id: Id;
	/** Nested booths, same semantics as `VenuePayload.floors` (ADM-008). */
	booths?: NestedBoothPayload[];
}

export interface Booth {
	id: Id;
	name: string;
	max_number_of_participants: number | null;
	available_equipment: Equipment;
	allow_attendee_registration: boolean;
	room_id: Id;
	room_name: string;
	floor_id: Id;
	floor_name: string;
	venue_id: Id;
	venue_name: string;
	/** `"<venue> - <floor> - <room> - <booth>"` (Booth::__toString, BR-050). */
	label: string;
}

export interface BoothPayload {
	name: string;
	room_id: Id;
	max_number_of_participants: number | null;
	available_equipment: Equipment;
	allow_attendee_registration: boolean;
}

// ---------------------------------------------------------------------------------------------
// Events & time slots

export interface Event {
	id: Id;
	name: string;
	slug: string;
	description: string;
	is_online_event: boolean;
	allow_activity_registration: boolean;
	allow_attendee_registration: boolean;
	locale: string | null;
	url: string | null;
	contact_name: string | null;
	contact_email: string | null;
	contact_phone: string | null;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	is_published: boolean;
	/** V-01 (docs/VOLUNTEERS.md): the public volunteer registration form is open. */
	allow_volunteer_registration: boolean;
	venue_id: Id;
	venue_name: string;
	creator_ids: Id[];
	/** Creators with `name = "username (email)"`, sorted by username. */
	creators: Ref[];
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

export interface EventPayload {
	name: string;
	description: string;
	venue_id: Id;
	is_online_event: boolean;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	allow_activity_registration: boolean;
	allow_attendee_registration: boolean;
	is_published: boolean;
	/** V-01: BR-051 default `false` when omitted (so an omitted flag closes the registration). */
	allow_volunteer_registration?: boolean;
	locale: string | null;
	url: string | null;
	contact_name: string | null;
	contact_email: string | null;
	contact_phone: string | null;
	/** Users allowed to manage the event. A non-admin creator is always added back. */
	creator_ids: Id[];
}

export type EventSort = 'name' | 'starts_at' | 'ends_at' | 'created_at';

export type TimeSlotSort = 'starts_at' | 'ends_at' | 'event_name' | 'booth_name';

export interface TimeSlot {
	id: Id;
	event_id: Id;
	event_name: string;
	booth_id: Id;
	booth_name: string;
	/** `"<venue> - <floor> - <room> - <booth>"` (BR-050). */
	booth_label: string;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	is_open: boolean;
	available_equipment: Equipment;
	/** `!is_open || has an accepted scheduled activity` (TimeSlot::isClosedForPlanning). */
	closed_for_planning: boolean;
	scheduled_activities_count: number;
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

export interface TimeSlotPayload {
	event_id: Id;
	booth_id: Id;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	is_open: boolean;
	available_equipment: Equipment;
}

// ---------------------------------------------------------------------------------------------
// Activities & schedules

export interface Activity {
	id: Id;
	name: string;
	description: string;
	max_number_of_participants: number | null;
	needed_equipment: Equipment;
	creator_ids: Id[];
	/** Creators with `name = "username (email)"`, sorted by username. */
	creators: Ref[];
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

export type ActivitySort = 'name' | 'max_number_of_participants' | 'created_at';
export type ScheduledActivitySort = 'starts_at' | 'state' | 'activity_name' | 'created_at';
export type AttendeeSort = 'name' | 'number_of_attendees';

export interface ActivityPayload {
	name: string;
	description: string;
	max_number_of_participants: number | null;
	needed_equipment: Equipment;
	creator_ids: Id[];
}

export type ScheduledActivityState = 'created' | 'pending_review' | 'rejected' | 'accepted';

export const SCHEDULED_ACTIVITY_STATES: readonly ScheduledActivityState[] = [
	'created',
	'pending_review',
	'rejected',
	'accepted'
];

export interface ScheduledActivity {
	id: Id;
	state: ScheduledActivityState;
	activity_id: Id;
	activity_name: string;
	time_slot_id: Id;
	event_id: Id;
	event_name: string;
	booth_id: Id;
	booth_name: string;
	/** `"<venue> - <floor> - <room> - <booth>"` (BR-050). */
	booth_label: string;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	submitted_by_id: Id | null;
	submitted_by_username: string | null;
	/** `state` is `created` or `pending_review` (ScheduledActivity::canChangeState). */
	can_change_state: boolean;
	attendees_count: number;
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

export interface ScheduledActivityPayload {
	activity_id: Id;
	time_slot_id: Id;
}

export interface Attendee {
	id: Id;
	name: string;
	number_of_attendees: number;
	scheduled_activity_id: Id;
	registered_by_id: Id;
	registered_by_username: string;
}

/** Public attendee registration (PUB-006, `register_attendee`). */
export interface AttendeeRegistrationPayload {
	name: string;
	number_of_attendees: number;
	/** Anonymous web visitors only (ignored otherwise). */
	email?: string | null;
}

/** Public activity proposal (PUB-007, `submit_activity_to_slot`). */
export interface ActivitySubmissionPayload {
	/** Anonymous web visitors only (ignored otherwise). */
	email?: string | null;
	/** One of "my activities" (BR-036). Ignored when `new_activity` is given (BR-034). */
	activity_id?: Id | null;
	new_activity?: {
		name: string;
		description?: string;
		max_number_of_participants?: number | null;
	} | null;
}

/** Option of the time slot select of the scheduled activity form (BR-050 label built by the UI). */
export interface TimeSlotOption {
	id: Id;
	event_id: Id;
	event_name: string;
	booth_label: string;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	closed_for_planning: boolean;
}

/** Option of the booth select of the time slot form. */
export interface BoothOption extends Ref {
	/** `"<venue> - <floor> - <room> - <booth>"` (BR-050). */
	label: string;
	venue_id: Id;
}

// ---------------------------------------------------------------------------------------------
// Dashboard (ADM-002, OQ-028: same cards for every user, counts scoped to what they own)

export interface DashboardData {
	events: number;
	upcoming_events: number;
	venues: number;
	activities: number;
	time_slots: number;
	scheduled_activities: Record<ScheduledActivityState, number>;
	/** Admins only (`null` for others). */
	users: number | null;
}

// ---------------------------------------------------------------------------------------------
// Calendar (admin) — shapes consumed by @event-calendar `resourceTimelineDay` (ADM-016, OQ-029)

export interface CalendarResource {
	id: Id;
	title: string;
	/** Floors have rooms, rooms have booths; booths have no `children`. */
	children?: CalendarResource[];
	extendedProps: { slot_type: 'floor' | 'room' | 'booth' };
}

/**
 * One calendar event (legacy `Event::getCalendarSchedulesJson`): a scheduled activity
 * (`type: 'activity'`, `id` = scheduled activity id, `color` = state colour BR-015) or a time slot
 * without any scheduled activity (`type: 'empty_slot'`, `id` = time slot id, colour `#000`).
 */
export interface CalendarEntry {
	id: Id;
	resourceId: Id;
	title: string;
	/** Local wall-clock `YYYY-MM-DDTHH:mm:ss` (OQ-011: no timezone conversion). */
	start: DateTimeString;
	end: DateTimeString;
	color: string;
	extendedProps: {
		type: 'activity' | 'empty_slot';
		time_slot_id: Id;
		/** Activities only. */
		description?: string;
		state?: ScheduledActivityState;
		/** Activities only: the state can change and the user may validate it (BR-052). */
		can_be_validated?: boolean;
	};
}

export interface CalendarData {
	event: Event;
	/** Upcoming events the user can manage (event picker, ADM-015). */
	events: Ref[];
	resources: CalendarResource[];
	entries: CalendarEntry[];
	/** Distinct start hours (`HH`) of the time slots, sorted (`CalendarController::getHours`). */
	hours: string[];
	filter_states: ScheduledActivityState[];
	/** `allowSelection` (ADM-017): admin or owner of the event (OQ-006). */
	can_create_time_slots: boolean;
}

// ---------------------------------------------------------------------------------------------
// Public site

export interface PublicEventSummary {
	id: Id;
	name: string;
	slug: string;
	/** Raw description (PUB-002 strips tags and truncates it). */
	description: string;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	venue_name: string;
	venue_city: string | null;
	/** Non-empty address parts joined with ", " (OQ-030), `""` when none. */
	venue_address: string;
	is_online_event: boolean;
	allow_activity_registration: boolean;
	allow_attendee_registration: boolean;
}

export interface PublicVenue extends Address {
	id: Id;
	name: string;
	map_image: string | null;
	map_width: number | null;
	map_height: number | null;
}

export interface PublicScheduledActivity {
	id: Id;
	activity_id: Id;
	activity_name: string;
	activity_description: string;
	max_number_of_participants: number | null;
	state: ScheduledActivityState;
	attendees_count: number;
	/** BR-019: accepted, event and booth allow attendee registration. */
	can_be_registered_to: boolean;
	/** The current user already registered to it (BR-031), always `false` for anonymous. */
	user_registered: boolean;
}

export interface PublicTimeSlot {
	id: Id;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	booth_id: Id;
	booth_name: string;
	room_id: Id;
	room_name: string;
	floor_id: Id;
	floor_name: string;
	closed_for_planning: boolean;
	/** The accepted activity (accepted card), `null` for an open slot (PUB-004). */
	accepted_activity: PublicScheduledActivity | null;
	/** Show "Propose an animation": not closed and the event allows proposals (OQ-026). */
	can_submit_activity: boolean;
}

export interface PublicEventView {
	event: PublicEventSummary;
	venue: PublicVenue;
	/** Event days (BR-020, OQ-015) → floors → rooms → time slots shown that day (BR-018, BR-021). */
	days: {
		/** `YYYY-MM-DD`. */
		date: string;
		floors: {
			id: Id;
			name: string;
			rooms: { id: Id; name: string; time_slots: PublicTimeSlot[] }[];
		}[];
	}[];
}

/** `get_public_time_slot` (PUB-007 page). */
export interface PublicTimeSlotPage {
	time_slot: PublicTimeSlot;
	event: PublicEventSummary;
	/** Activities the user created (BR-036), empty for anonymous visitors. */
	my_activities: Ref[];
}

/** `get_public_scheduled_activity` (PUB-006 page). */
export interface PublicScheduledActivityPage {
	scheduled_activity: PublicScheduledActivity;
	time_slot: PublicTimeSlot;
	event: PublicEventSummary;
	already_registered: boolean;
}

// ---------------------------------------------------------------------------------------------
// Volunteer management (docs/VOLUNTEERS.md, contract docs/COMMANDS.md §12)

/** Status of an application (V-08). */
export type VolunteerStatus = 'pending' | 'accepted' | 'rejected' | 'withdrawn';
export const VOLUNTEER_STATUSES: readonly VolunteerStatus[] = [
	'pending',
	'accepted',
	'rejected',
	'withdrawn'
];

/** `confirmed`: counts in the shift's capacity; `waitlisted`: waiting list (V-10, V-11). */
export type VolunteerAssignmentStatus = 'confirmed' | 'waitlisted';

/** BR-V-15: `understaffed` (confirmed < min), `full` (confirmed ≥ capacity), else `ok`. */
export type VolunteerFillStatus = 'understaffed' | 'ok' | 'full';

/** A period the volunteer declared available (BR-V-05). */
export interface VolunteerAvailability {
	starts_at: DateTimeString;
	ends_at: DateTimeString;
}

export interface VolunteerTeam {
	id: Id;
	event_id: Id;
	event_name: string;
	name: string;
	description: string;
	/** `#rrggbb` (lowercase) or `null`. */
	color: string | null;
	/** Team leads (V-02): user ids, and `Ref`s `"username (email)"` sorted by username. */
	lead_ids: Id[];
	leads: Ref[];
	posts_count: number;
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

export interface VolunteerTeamPayload {
	event_id: Id;
	name: string;
	description?: string;
	color?: string | null;
	/** Omitted: `[]` on create, unchanged on update. */
	lead_ids?: Id[];
}

export type VolunteerTeamSort = 'name' | 'event_name' | 'created_at';

export interface VolunteerPost {
	id: Id;
	team_id: Id;
	team_name: string;
	team_color: string | null;
	event_id: Id;
	event_name: string;
	name: string;
	instructions: string;
	required_skills: string[];
	booth_id: Id | null;
	/** BR-050 label of the booth, `null` without booth. */
	booth_label: string | null;
	shifts_count: number;
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

export interface VolunteerPostPayload {
	team_id: Id;
	name: string;
	instructions?: string;
	required_skills?: string[];
	booth_id?: Id | null;
}

export type VolunteerPostSort = 'name' | 'team_name' | 'created_at';

/** The activity time slot a volunteer shift is attached to (V-05). */
export interface VolunteerShiftTimeSlot {
	id: Id;
	booth_label: string;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	/** Name of the accepted activity of the slot, `null` when none. */
	activity_name: string | null;
}

export interface VolunteerShift {
	id: Id;
	post_id: Id;
	post_name: string;
	team_id: Id;
	team_name: string;
	team_color: string | null;
	event_id: Id;
	event_name: string;
	booth_label: string | null;
	time_slot_id: Id | null;
	time_slot: VolunteerShiftTimeSlot | null;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	min_volunteers: number;
	/** `null` = `min_volunteers` (BR-V-02). */
	max_volunteers: number | null;
	/** `max_volunteers ?? min_volunteers`. */
	capacity: number;
	is_open: boolean;
	confirmed_count: number;
	waitlisted_count: number;
	fill_status: VolunteerFillStatus;
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

export interface VolunteerShiftPayload {
	post_id: Id;
	time_slot_id?: Id | null;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	/** Default 1. */
	min_volunteers?: number;
	max_volunteers?: number | null;
	/** Self sign-up allowed (V-10), default `true`. */
	is_open?: boolean;
}

export type VolunteerShiftSort = 'starts_at' | 'post_name' | 'team_name';

export interface Volunteer {
	id: Id;
	event_id: Id;
	event_name: string;
	user_id: Id | null;
	username: string | null;
	name: string;
	email: string | null;
	phone: string | null;
	skills: string[];
	/** Written by the volunteer. */
	message: string;
	/** Internal notes of the organisers. */
	notes: string;
	status: VolunteerStatus;
	/** Preferred teams (ids, and `Ref`s sorted by name). */
	team_ids: Id[];
	teams: Ref[];
	availabilities: VolunteerAvailability[];
	confirmed_count: number;
	waitlisted_count: number;
	/** BR-V-14, whole minutes. */
	planned_minutes: number;
	worked_minutes: number;
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

/** `create_volunteer` / `update_volunteer` (organisers, V-07). */
export interface VolunteerPayload {
	event_id: Id;
	name: string;
	email?: string | null;
	phone?: string | null;
	skills?: string[];
	message?: string;
	notes?: string;
	/** Create: default `accepted`. Update: omitted = unchanged (a change runs BR-V-13). */
	status?: VolunteerStatus;
	team_ids?: Id[];
	availabilities?: VolunteerAvailability[];
}

export type VolunteerSort = 'name' | 'status' | 'created_at';

export interface VolunteerAssignment {
	id: Id;
	shift_id: Id;
	volunteer_id: Id;
	volunteer_name: string;
	status: VolunteerAssignmentStatus;
	checked_in_at: DateTimeString | null;
	checked_out_at: DateTimeString | null;
	no_show: boolean;
	/** Duration of the shift when `confirmed`, else 0 (BR-V-14). */
	planned_minutes: number;
	/** `checked_out_at − checked_in_at` when both are set, else 0. */
	worked_minutes: number;
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

/** Fill rate of a team, a post or the whole event (BR-V-15). */
export interface VolunteerFillStats {
	/** Σ `min_volunteers`. */
	needed: number;
	/** Σ capacities. */
	capacity: number;
	confirmed: number;
	waitlisted: number;
	shifts_count: number;
	/** Shifts whose `fill_status` is `understaffed`. */
	understaffed_count: number;
}

export interface VolunteerTeamStats extends VolunteerFillStats {
	id: Id;
	name: string;
	description: string;
	color: string | null;
	lead_ids: Id[];
}

export interface VolunteerPostStats extends VolunteerFillStats {
	id: Id;
	team_id: Id;
	name: string;
	instructions: string;
	required_skills: string[];
	booth_id: Id | null;
	booth_label: string | null;
}

export interface VolunteerShiftDetail extends VolunteerShift {
	/** Confirmed first, then waitlisted; each by `created_at`, then id. */
	assignments: VolunteerAssignment[];
}

/** Event information of the volunteering pages. */
export interface VolunteeringEvent {
	id: Id;
	name: string;
	slug: string;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	is_published: boolean;
	allow_volunteer_registration: boolean;
}

/** `get_volunteering_overview`: dashboard (V-13), planning (V-14), assignment and attendance. */
export interface VolunteeringOverview {
	event: VolunteeringEvent;
	/** `volunteering.manage`: settings, teams, applications. */
	can_manage: boolean;
	/** Teams whose posts, shifts and assignments the user manages (`volunteer_team.manage`). */
	managed_team_ids: Id[];
	teams: VolunteerTeamStats[];
	posts: VolunteerPostStats[];
	shifts: VolunteerShiftDetail[];
	/** Every application of the event, by name. */
	volunteers: Volunteer[];
	status_counts: Record<VolunteerStatus, number>;
	/** Accepted volunteers without any confirmed assignment, by name. */
	unassigned_volunteer_ids: Id[];
	totals: VolunteerFillStats & { planned_minutes: number; worked_minutes: number };
}

/** The current user's application (`notes` are internal and never sent). */
export interface MyVolunteerApplication {
	id: Id;
	event_id: Id;
	name: string;
	email: string | null;
	phone: string | null;
	skills: string[];
	message: string;
	status: VolunteerStatus;
	team_ids: Id[];
	teams: Ref[];
	availabilities: VolunteerAvailability[];
	created_at: DateTimeString;
	updated_at: DateTimeString;
}

/** One of the current user's assignments (V-15). */
export interface MyVolunteerAssignment {
	id: Id;
	shift_id: Id;
	status: VolunteerAssignmentStatus;
	checked_in_at: DateTimeString | null;
	checked_out_at: DateTimeString | null;
	no_show: boolean;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	post_name: string;
	post_instructions: string;
	team_name: string;
	booth_label: string | null;
	/** BR-V-11: not checked in yet. */
	can_withdraw: boolean;
}

/** A shift open to self sign-up (V-10) the current user is not on. */
export interface OpenVolunteerShift {
	id: Id;
	post_id: Id;
	post_name: string;
	post_instructions: string;
	required_skills: string[];
	team_id: Id;
	team_name: string;
	team_color: string | null;
	booth_label: string | null;
	starts_at: DateTimeString;
	ends_at: DateTimeString;
	capacity: number;
	confirmed_count: number;
	waitlisted_count: number;
	fill_status: VolunteerFillStatus;
	/** Overlaps one of the user's confirmed assignments (sign-up refused, BR-V-09 rule 4). */
	overlaps: boolean;
	/** Inside one of the declared availabilities (or no availability declared, BR-V-05). */
	available: boolean;
}

/** `get_my_volunteering` ("Mon bénévolat", V-15). */
export interface MyVolunteering {
	event: PublicEventSummary;
	allow_volunteer_registration: boolean;
	application: MyVolunteerApplication | null;
	assignments: MyVolunteerAssignment[];
	/** Only when the application is accepted, else `[]`. */
	open_shifts: OpenVolunteerShift[];
	planned_minutes: number;
	worked_minutes: number;
}

/** A team shown on the public registration form. */
export interface PublicVolunteerTeam {
	id: Id;
	name: string;
	description: string;
	color: string | null;
}

/** `get_volunteer_registration` (public form, V-06). */
export interface VolunteerRegistrationPage {
	event: PublicEventSummary;
	/** `allow_volunteer_registration` of the event. */
	is_open: boolean;
	teams: PublicVolunteerTeam[];
	/** Status of the context user's application, `null` when none (or anonymous). */
	application_status: VolunteerStatus | null;
}

/** `register_volunteer` (public form, V-06, BR-V-07). */
export interface VolunteerRegistrationPayload {
	name: string;
	/** Anonymous web visitors only (ignored otherwise). */
	email?: string | null;
	phone?: string | null;
	skills?: string[];
	team_ids?: Id[];
	availabilities?: VolunteerAvailability[];
	message?: string;
}

/**
 * Instances of the Tauri app (docs/INSTANCES.md §2): app commands `list_instances`,
 * `add_instance`, `update_instance`, `remove_instance`, `select_instance` (not in the shared
 * command registry), mirrored by `src-tauri/src/instances.rs`.
 */
export type InstanceKind = 'local' | 'remote';

export interface Instance {
	id: string;
	name: string;
	kind: InstanceKind;
	/** Normalised base URL of a remote instance; `null` for a local one. */
	url: string | null;
	created_at: string;
	/** Remote instance with a session token (always `false` for a local one). */
	logged_in: boolean;
}

/** `list_instances`: instances ordered by `created_at`, then name. */
export interface InstancesState {
	active_id: string;
	instances: Instance[];
}

/** `add_instance` / `update_instance` (`url` is ignored for a local instance). */
export interface InstancePayload {
	name: string;
	kind: InstanceKind;
	url?: string | null;
}
