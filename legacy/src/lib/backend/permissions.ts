import type { CurrentUser, Id, ScheduledActivityState } from '#lib/types.ts';
import { forbidden, unauthenticated } from './errors.ts';
import type { CommandContext } from './context.ts';

/**
 * Authorization rules: port of `src/Security/Voter/*` and of the "creators" restrictions of the
 * EasyAdmin controllers (`src/Controller/Admin/*`). Pure functions, no database access: commands
 * load the subject's creators, then ask. The Rust backend mirrors this file in
 * `src-tauri/src/permissions.rs`, and both are tested with the same table of cases.
 *
 * Legacy rules:
 * - `ROLE_ADMIN` can do everything (every voter starts with the admin check; ROLE_ADMIN > ROLE_USER).
 * - Anonymous users can do nothing in the backoffice.
 * - Deleting venues/floors/rooms/booths, events, activities, time slots and scheduled activities is
 *   admin-only (`CAN_DELETE_*` attributes always vote "no" for non-admins).
 * - Otherwise a user can view/edit an object when they are one of its creators
 *   (`User::isOwnerOf`). Floors, rooms and booths use the creators of their venue
 *   (`Floor::getCreators()` → venue), time slots those of their event.
 * - A scheduled activity can be accepted/rejected by the creators of its event, only while its
 *   state is `created` or `pending_review` (`ScheduledActivityVoter::CAN_VALIDATE_SCHEDULE`).
 *   It is visible to its submitter (`ScheduledActivityCrudController` index filter) and to the
 *   creators of its event (calendar).
 * - Users are managed by admins only (`UsersCrudController::setEntityPermission('ROLE_ADMIN')`).
 * - Any authenticated user can create venues, events and activities; non-admin creators are
 *   added to the creators of what they create (`persistEntity()` of Event/Activity controllers).
 */

export type Permission =
	| 'venue.create'
	| 'venue.view'
	| 'venue.edit'
	| 'venue.delete'
	| 'event.create'
	| 'event.view'
	| 'event.edit'
	| 'event.delete'
	| 'activity.create'
	| 'activity.view'
	| 'activity.edit'
	| 'activity.delete'
	| 'time_slot.view'
	| 'time_slot.edit'
	| 'time_slot.delete'
	| 'scheduled_activity.view'
	| 'scheduled_activity.validate'
	| 'scheduled_activity.delete'
	| 'user.manage'
	// Volunteer management (docs/VOLUNTEERS.md C.2): the subject's `creator_ids` are
	// - `volunteering.manage`: the event's creators (settings, teams and their leads, applications);
	// - `volunteer_team.manage`: the event's creators + the team's leads (posts, shifts,
	//   assignments, attendance of that team);
	// - `volunteer.view`: the event's creators + the leads of every team of the event.
	| 'volunteering.manage'
	| 'volunteer_team.manage'
	| 'volunteer.view';

/**
 * What a permission is checked against. `creator_ids` are the ids of the users owning the object:
 * - venue / floor / room / booth → the venue's creators;
 * - event / time slot → the event's creators;
 * - activity → the activity's creators;
 * - scheduled activity → the event's creators, plus its submitter and `schedule_state`.
 */
export interface Subject {
	creator_ids: readonly Id[];
	submitted_by_id?: Id | null;
	schedule_state?: ScheduledActivityState;
}

const ADMIN_ONLY: ReadonlySet<Permission> = new Set([
	'venue.delete',
	'event.delete',
	'activity.delete',
	'time_slot.delete',
	'scheduled_activity.delete',
	'user.manage'
]);

const ANY_USER: ReadonlySet<Permission> = new Set([
	'venue.create',
	'event.create',
	'activity.create'
]);

export function isAdmin(user: CurrentUser | null): boolean {
	return !!user && user.roles.includes('ROLE_ADMIN');
}

export function isOwnerOf(user: CurrentUser, subject: Subject): boolean {
	return subject.creator_ids.includes(user.id);
}

export function canChangeState(state: ScheduledActivityState): boolean {
	return state === 'created' || state === 'pending_review';
}

export function isGranted(
	user: CurrentUser | null,
	permission: Permission,
	subject?: Subject
): boolean {
	if (!user) {
		return false;
	}
	if (isAdmin(user)) {
		return true;
	}
	if (ANY_USER.has(permission)) {
		return true;
	}
	if (ADMIN_ONLY.has(permission) || !subject) {
		return false;
	}
	switch (permission) {
		case 'scheduled_activity.view':
			return (
				isOwnerOf(user, subject) ||
				(!!subject.submitted_by_id && subject.submitted_by_id === user.id)
			);
		case 'scheduled_activity.validate':
			return (
				!!subject.schedule_state &&
				canChangeState(subject.schedule_state) &&
				isOwnerOf(user, subject)
			);
		default:
			return isOwnerOf(user, subject);
	}
}

/**
 * Restriction to apply to `list_*` queries: `null` = no restriction (admin), otherwise only the
 * objects whose creators include this user id (legacy `createIndexQueryBuilder` overrides).
 */
export function ownerScope(user: CurrentUser): Id | null {
	return isAdmin(user) ? null : user.id;
}

/** Throws `unauthenticated` without user. Returns the user for convenience. */
export function requireUser(ctx: CommandContext): CurrentUser {
	if (!ctx.user) {
		throw unauthenticated();
	}
	return ctx.user;
}

/** Throws `unauthenticated` without user, `forbidden` when the permission is denied. */
export function denyUnlessGranted(
	ctx: CommandContext,
	permission: Permission,
	subject?: Subject
): CurrentUser {
	const user = requireUser(ctx);
	if (!isGranted(user, permission, subject)) {
		throw forbidden();
	}
	return user;
}
