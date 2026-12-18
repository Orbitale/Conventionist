/**
 * Lecture TOLÉRANTE des données d'un conflit 409 du domaine « lieux et plans ».
 *
 * Le contrat fixe les codes (`has_dependents`, `number_taken`, `slot_overlap`…) mais pas la forme
 * de `data`. Hypothèse retenue, alignée sur le 409 `has_dependents` de la suppression de compte
 * (chantier C1) : `{ blockers: [{ code, objectType, objectId, label }], hiddenCount }`. Toute autre
 * forme raisonnable (liste de chaînes, `name`, `others`…) est acceptée sans erreur.
 */
import { ApiError, ConflictError } from '#lib/api/errors.ts';

export type Blocker = { label: string; objectType: string | undefined };
export type Blockers = { items: Blocker[]; hiddenCount: number };

const LIST_KEYS = ['blockers', 'dependents', 'items', 'slots', 'references'];
const COUNT_KEYS = ['hiddenCount', 'otherCount', 'others', 'hidden', 'unreadableCount'];
const LABEL_KEYS = ['label', 'name', 'title', 'fullName'];

function asRecord(value: unknown): Record<string, unknown> | undefined {
	return typeof value === 'object' && value !== null && !Array.isArray(value)
		? (value as Record<string, unknown>)
		: undefined;
}

/** L'API nomme les types `time_slot` ou `TimeSlot` selon le domaine : une seule forme pour les libellés. */
const typeKey = (type: string): string => type.replace(/([a-z0-9])([A-Z])/g, '$1_$2').toLowerCase();

/** Ce qui bloque une suppression, une dépublication ou un déplacement (RT-03, SEC-21). */
export function parseBlockers(data: unknown): Blockers {
	const record = asRecord(data);
	const rawList = Array.isArray(data)
		? data
		: (LIST_KEYS.map((key) => record?.[key]).find(Array.isArray) ?? []);
	const items: Blocker[] = [];
	for (const raw of rawList as unknown[]) {
		if (typeof raw === 'string' && raw.trim() !== '') {
			items.push({ label: raw, objectType: undefined });
			continue;
		}
		const entry = asRecord(raw);
		const label = LABEL_KEYS.map((key) => entry?.[key]).find(
			(value): value is string => typeof value === 'string' && value.trim() !== ''
		);
		if (!label) continue;
		const type = entry?.objectType ?? entry?.type;
		items.push({ label, objectType: typeof type === 'string' ? typeKey(type) : undefined });
	}
	const count = COUNT_KEYS.map((key) => record?.[key]).find(
		(value): value is number => typeof value === 'number' && value > 0
	);
	return { items, hiddenCount: count ?? 0 };
}

/** Blocages d'une erreur 409 `code`, ou `undefined` si l'erreur est autre. */
export function blockersOf(error: unknown, code = 'has_dependents'): Blockers | undefined {
	return error instanceof ConflictError && error.code === code
		? parseBlockers(error.data)
		: undefined;
}

export type NumberOwner = { elementId: string | undefined; name: string | undefined };

/** Élément qui porte déjà le numéro demandé (409 `number_taken`, FS PLAN-08). */
export function numberTakenOwner(error: unknown): NumberOwner | undefined {
	if (!(error instanceof ConflictError) || error.code !== 'number_taken') return undefined;
	const data = asRecord(error.data);
	const nested = asRecord(data?.element) ?? data;
	const id = nested?.elementId ?? nested?.id;
	const name = nested?.locationFullName ?? nested?.fullName ?? nested?.name;
	return {
		elementId: typeof id === 'string' ? id : undefined,
		name: typeof name === 'string' ? name : undefined
	};
}

/** Code stable d'une erreur d'API, s'il y en a un. */
export function errorCode(error: unknown): string | undefined {
	return error instanceof ApiError ? error.code : undefined;
}
