/** Valeurs du formulaire d'activité ↔ corps de l'API (FS PROP-02). Fonctions pures. */
import type { ActivityInput } from '#lib/api/generated/model/activityInput.ts';
import type { MyActivity } from '#lib/account/types.ts';
import { ACTIVITY_TYPES } from '#lib/site/schedule.ts';

export type ActivityType = (typeof ACTIVITY_TYPES)[number];

export type ActivityValues = {
	name: string;
	type: string;
	description: string;
	usualDurationMinutes: number | null;
	minParticipants: number | null;
	maxParticipants: number | null;
	audience: string;
	requiredEquipment: string;
	specialNeeds: string;
};

/** Bornes des nombres ; les longueurs de texte sont dans `ui/form/limits.ts`. */
const BOUNDS = {
	durationMin: 5,
	durationMax: 1440,
	participants: 100_000
} as const;

export const EMPTY_ACTIVITY: ActivityValues = {
	name: '',
	type: '',
	description: '',
	usualDurationMinutes: null,
	minParticipants: null,
	maxParticipants: null,
	audience: '',
	requiredEquipment: '',
	specialNeeds: ''
};

export function activityValues(activity: MyActivity): ActivityValues {
	return {
		name: activity.name,
		type: activity.type,
		description: activity.description ?? '',
		usualDurationMinutes: activity.usualDurationMinutes ?? null,
		minParticipants: activity.minParticipants ?? null,
		maxParticipants: activity.maxParticipants ?? null,
		audience: activity.audience ?? '',
		requiredEquipment: activity.requiredEquipment ?? '',
		specialNeeds: activity.specialNeeds ?? ''
	};
}

const isType = (value: string): value is ActivityType =>
	(ACTIVITY_TYPES as readonly string[]).includes(value);

const text = (value: string): string | null => value.trim() || null;

export function toActivityInput(values: ActivityValues): ActivityInput {
	return {
		name: values.name.trim(),
		type: isType(values.type) ? values.type : 'other',
		description: text(values.description),
		usualDurationMinutes: values.usualDurationMinutes,
		minParticipants: values.minParticipants,
		maxParticipants: values.maxParticipants,
		audience: text(values.audience),
		requiredEquipment: text(values.requiredEquipment),
		specialNeeds: text(values.specialNeeds)
	};
}

function outside(value: number | null, min: number, max: number): boolean {
	return value !== null && (!Number.isInteger(value) || value < min || value > max);
}

/** Champ → clé du message (sous `activities.violation`). */
export function activityProblems(
	values: ActivityValues
): Partial<Record<keyof ActivityValues, string>> {
	const problems: Partial<Record<keyof ActivityValues, string>> = {};
	if (!values.name.trim()) problems.name = 'nameRequired';
	if (!isType(values.type)) problems.type = 'typeRequired';
	if (outside(values.usualDurationMinutes, BOUNDS.durationMin, BOUNDS.durationMax)) {
		problems.usualDurationMinutes = 'duration';
	}
	if (outside(values.minParticipants, 1, BOUNDS.participants)) {
		problems.minParticipants = 'participants';
	}
	if (outside(values.maxParticipants, 1, BOUNDS.participants)) {
		problems.maxParticipants = 'participants';
	} else if (
		values.minParticipants !== null &&
		values.maxParticipants !== null &&
		values.maxParticipants < values.minParticipants
	) {
		problems.maxParticipants = 'maxBelowMin';
	}
	return problems;
}

/**
 * Champs publics figés dans les séances déjà placées (PROP-14) : les changer crée une demande de
 * mise à jour, visible du public seulement après validation par l'organisation.
 */
export function changesPublicFields(before: ActivityValues, after: ActivityValues): boolean {
	return (['name', 'type', 'description', 'audience'] as const).some(
		(field) => before[field].trim() !== after[field].trim()
	);
}
