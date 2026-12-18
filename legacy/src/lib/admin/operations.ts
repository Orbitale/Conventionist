/**
 * Back-office cruds and operations, without imports: also used by the `operation` route param
 * matcher (`src/params.ts`, which must not import JSON, so not `paths.ts`).
 */

/**
 * Back-office resources (`[crud]` segment of `/{locale}/admin/[crud]/[operation]/[[id]]`, SvelteAdmin
 * routes, docs/SVELTEADMIN.md §4). Same names as the sections of the earlier hand-written admin.
 */
export const ADMIN_CRUDS = [
	'events',
	'venues',
	'floors',
	'rooms',
	'booths',
	'activities',
	'time-slots',
	'scheduled-activities',
	'users',
	// Volunteer management (docs/VOLUNTEERS.md C.4).
	'volunteer-teams',
	'volunteer-posts',
	'volunteer-shifts',
	'volunteers'
] as const;
export type AdminCrud = (typeof ADMIN_CRUDS)[number];

/** Operations of the back-office cruds (`[operation=operation]` segment). */
export const ADMIN_OPERATIONS = ['list', 'new', 'edit', 'view'] as const;
export type AdminOperation = (typeof ADMIN_OPERATIONS)[number];

/**
 * Operations of each crud (`dashboard.ts`; a test keeps both in sync). Any other
 * `/{crud}/{operation}` answers a real 404 (REVIEW-SVELTEADMIN SA-06).
 */
export const ADMIN_CRUD_OPERATIONS: Record<AdminCrud, readonly AdminOperation[]> = {
	events: ADMIN_OPERATIONS,
	venues: ADMIN_OPERATIONS,
	floors: ADMIN_OPERATIONS,
	rooms: ADMIN_OPERATIONS,
	booths: ADMIN_OPERATIONS,
	activities: ADMIN_OPERATIONS,
	'time-slots': ADMIN_OPERATIONS,
	// Proposals are not edited: they are accepted or rejected (BR-013).
	'scheduled-activities': ['list', 'new', 'view'],
	users: ADMIN_OPERATIONS,
	'volunteer-teams': ADMIN_OPERATIONS,
	'volunteer-posts': ADMIN_OPERATIONS,
	'volunteer-shifts': ADMIN_OPERATIONS,
	volunteers: ADMIN_OPERATIONS
};

/** `crud` has the operation `operation`. */
export function hasAdminOperation(crud: string, operation: string): boolean {
	return (
		isAdminCrud(crud) && (ADMIN_CRUD_OPERATIONS[crud] as readonly string[]).includes(operation)
	);
}

export function isAdminCrud(value: string | null | undefined): value is AdminCrud {
	return !!value && (ADMIN_CRUDS as readonly string[]).includes(value);
}

/**
 * Operations on one item: their URL ends with the item's id, `/{locale}/admin/{crud}/{operation}/{id}`
 * (no `?id=`). The other ones (`list`, `new`) have no id segment.
 */
export function isItemOperation(operation: string): boolean {
	return operation !== 'list' && operation !== 'new';
}
