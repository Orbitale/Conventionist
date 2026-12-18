/**
 * Chevauchement de créneaux (FS PROG-R2), calculé dans l'interface pour PRÉVENIR avant l'envoi ;
 * le serveur reste seul juge (409 `slot_overlap`, sous verrou).
 */
import { ConflictError } from '#lib/api/errors.ts';
import { ancestorsOf, type LocationLike } from '#lib/venues/tree.ts';
import { overlapsInTime, type Period } from './days.ts';

export type SlotLike = Period & { id: string; locationId: string; exclusive: boolean };

/** Vrai si `ancestorId` contient (strictement) l'emplacement `id`. */
export function isAncestor(
	nodes: readonly LocationLike[],
	ancestorId: string,
	id: string
): boolean {
	const node = nodes.find((candidate) => candidate.id === id);
	return node !== undefined && ancestorsOf(nodes, node).some((parent) => parent.id === ancestorId);
}

/**
 * Deux créneaux se chevauchent s'ils se recoupent dans le temps et visent le même emplacement, ou
 * si l'un vise un ancêtre de l'autre ET occupe tout cet emplacement.
 */
export function slotsOverlap(
	a: Omit<SlotLike, 'id'>,
	b: Omit<SlotLike, 'id'>,
	nodes: readonly LocationLike[]
): boolean {
	if (!overlapsInTime(a, b)) return false;
	if (a.locationId === b.locationId) return true;
	return (
		(a.exclusive && isAncestor(nodes, a.locationId, b.locationId)) ||
		(b.exclusive && isAncestor(nodes, b.locationId, a.locationId))
	);
}

/** Créneaux existants que gênerait le candidat ; `ignoreId` : le créneau en cours de modification. */
export function findConflicts<T extends SlotLike>(
	candidate: Omit<SlotLike, 'id'>,
	slots: readonly T[],
	nodes: readonly LocationLike[],
	ignoreId?: string
): T[] {
	if (!(Date.parse(candidate.endsAt) > Date.parse(candidate.startsAt))) return [];
	return slots.filter((slot) => slot.id !== ignoreId && slotsOverlap(candidate, slot, nodes));
}

export type SlotConflict = Period & { id: string; locationId: string };

/** Créneaux nommés par un refus 409 (`slot_overlap` → `conflicts`, `slots_out_of_range` → `slots`). */
export function conflictingSlots(error: unknown): SlotConflict[] | undefined {
	if (!(error instanceof ConflictError)) return undefined;
	const field =
		error.code === 'slot_overlap'
			? 'conflicts'
			: error.code === 'slots_out_of_range'
				? 'slots'
				: undefined;
	if (!field) return undefined;
	const raw = error.problem[field];
	if (!Array.isArray(raw)) return [];
	return raw.filter(
		(item): item is SlotConflict =>
			typeof item === 'object' &&
			item !== null &&
			['id', 'locationId', 'startsAt', 'endsAt'].every(
				(key) => typeof (item as Record<string, unknown>)[key] === 'string'
			)
	);
}
