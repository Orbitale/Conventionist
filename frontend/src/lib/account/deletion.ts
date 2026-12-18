/** Ce qui empêche la suppression du compte (FS CPT-06, RT-03). Fonctions pures. */
import { ConflictError } from '#lib/api/errors.ts';

export type Blocker = { code: string; objectType: string; objectId: string; label: string };

const text = (value: unknown): string => (typeof value === 'string' ? value : '');

export function blockersOf(error: unknown): Blocker[] | undefined {
	if (!(error instanceof ConflictError) || error.code !== 'has_dependents') return undefined;
	const { blockers } = error.data as { blockers?: unknown };
	if (!Array.isArray(blockers)) return [];
	return blockers.map((raw: Record<string, unknown>) => ({
		code: text(raw.code),
		objectType: text(raw.objectType).toLowerCase(),
		objectId: text(raw.objectId),
		label: text(raw.label)
	}));
}

/** Page où lever le blocage, si « Mon espace » ou l'organisation en a une. */
export function blockerPath({ code, objectType, objectId }: Blocker): string | undefined {
	if (!objectId) return undefined;
	if (code === 'sole_host_of_upcoming_session') return `/account/sessions/${objectId}`;
	if (code === 'last_host') return `/account/activities/${objectId}`;
	if (code === 'last_manager' && objectType === 'event') return `/manage/events/${objectId}`;
	if (code === 'last_manager' && objectType === 'venue') return `/manage/venues/${objectId}`;
	return undefined;
}

/** Codes expliqués dans `account.delete.blocker.<code>`. */
export const BLOCKER_CODES = [
	'last_manager',
	'sole_host_of_upcoming_session',
	'sole_team_lead',
	'last_host',
	'last_super_admin'
];
