/** Valeurs du formulaire de proposition ↔ corps de l'API (FS PROP-04). Fonctions pures. */
import { ValidationError } from '#lib/api/errors.ts';
import type { MyProposalSubmitProposalInput } from '#lib/api/generated/model/myProposalSubmitProposalInput.ts';
import type { ProposalSuggestionInput } from '#lib/api/generated/model/proposalSuggestionInput.ts';
import type { MyProposal } from '#lib/account/types.ts';
import { EMPTY_ACTIVITY, toActivityInput, type ActivityValues } from './activity.ts';
import { NO_SUGGESTION, type Suggestions } from './suggestions.ts';

export const NEW_ACTIVITY = 'new';
export const MAX_SESSIONS = 50;

export type ProposalValues = ActivityValues & {
	/** Identifiant d'une activité existante, ou `new`. */
	activityId: string;
	desiredSessionCount: number | null;
	suggestions: Suggestions;
	message: string;
};

export function emptyProposal(activityId: string): ProposalValues {
	return {
		...EMPTY_ACTIVITY,
		activityId,
		desiredSessionCount: 1,
		suggestions: NO_SUGGESTION,
		message: ''
	};
}

export function toSubmitInput(
	values: ProposalValues,
	suggestions: ProposalSuggestionInput[]
): MyProposalSubmitProposalInput {
	return {
		...(values.activityId === NEW_ACTIVITY
			? { newActivity: toActivityInput(values) }
			: { activityId: values.activityId }),
		desiredSessionCount: values.desiredSessionCount ?? 1,
		suggestions,
		message: values.message.trim() || null
	};
}

export function countProblem(count: number | null): boolean {
	return count === null || !Number.isInteger(count) || count < 1 || count > MAX_SESSIONS;
}

/** `newActivity.name` → `name` : l'erreur va sous le champ affiché. */
export function flattenActivityErrors(error: unknown): unknown {
	if (!(error instanceof ValidationError)) return error;
	return new ValidationError(error.status, {
		...error.problem,
		violations: error.violations.map((violation) => ({
			...violation,
			propertyPath: violation.propertyPath.replace(/^newActivity\./, '')
		}))
	});
}

/** Une proposition active : une seule par activité et par évènement, cinq au plus par évènement. */
export const isActiveProposal = ({ status }: Pick<MyProposal, 'status'>): boolean =>
	status === 'submitted' || status === 'shortlisted' || status === 'placed';

export const canEdit = ({ status, eventAvailable }: MyProposal): boolean =>
	status === 'submitted' && eventAvailable;
export const canWithdraw = ({ status }: Pick<MyProposal, 'status'>): boolean =>
	status === 'submitted' || status === 'shortlisted';
