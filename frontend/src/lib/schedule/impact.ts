/** Conséquences du déplacement d'une séance (FS PROG-04, PROG-08) et décisions à prendre avant de valider. */
import type {
	LinkedShiftDecisionInput,
	SessionChangeImpactJsonld
} from '#lib/api/generated/model/index.ts';

export type ShiftAction = LinkedShiftDecisionInput['action'];

export type ImpactChoice = {
	/** Décision par créneau bénévole lié ; par défaut il suit la séance. */
	shifts: Record<string, ShiftAction>;
	notify: boolean;
	reason: string;
};

export function defaultChoice(impact: SessionChangeImpactJsonld): ImpactChoice {
	return {
		shifts: Object.fromEntries(impact.linkedShifts.map(({ shiftId }) => [shiftId, 'shift'])),
		notify: true,
		reason: ''
	};
}

/** Champs communs de `updateTimeSlot` et `moveSession`. */
export function choiceInput(choice: ImpactChoice): {
	linkedShifts: LinkedShiftDecisionInput[];
	notify: boolean;
	reason: string | null;
} {
	return {
		linkedShifts: Object.entries(choice.shifts).map(([shiftId, action]) => ({ shiftId, action })),
		notify: choice.notify,
		reason: choice.notify && choice.reason.trim() !== '' ? choice.reason.trim() : null
	};
}
