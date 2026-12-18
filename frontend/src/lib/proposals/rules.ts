/** Décisions possibles selon l'état d'une proposition (FS PROP-07) ; le serveur reste seul juge. */
import type {
	ProposalForManagerJsonld,
	ProposalSuggestionViewJsonld
} from '#lib/api/generated/model/index.ts';
import type { GridItem } from '#lib/schedule/ScheduleGrid.svelte';

export type ProposalStatus = ProposalForManagerJsonld['status'];
export type Decision = 'shortlist' | 'decline' | 'reopen' | 'place';

const ALLOWED: Record<Decision, readonly ProposalStatus[]> = {
	shortlist: ['submitted'],
	decline: ['submitted', 'shortlisted'],
	reopen: ['declined'],
	place: ['shortlisted', 'placed']
};

export const canDecide = (decision: Decision, status: ProposalStatus): boolean =>
	ALLOWED[decision].includes(status);

export const STATUS_COLORS = {
	submitted: 'blue',
	shortlisted: 'teal',
	placed: 'green',
	declined: 'red',
	withdrawn: 'gray'
} as const satisfies Record<ProposalStatus, string>;

/** Séances prévues / souhaitées : « il reste à placer ». */
export function remainingSessions(
	proposal: Pick<ProposalForManagerJsonld, 'desiredSessionCount' | 'sessions'>
): number {
	const planned = proposal.sessions.filter((session) => session.status === 'planned').length;
	return Math.max(0, proposal.desiredSessionCount - planned);
}

/**
 * Suggestions de l'animateur à superposer à la frise. Une suggestion sans emplacement n'a pas de
 * colonne : elle ne figure que dans la liste.
 */
export function suggestionItems(
	suggestions: readonly ProposalSuggestionViewJsonld[],
	labels: { free: string; conflict: string }
): GridItem[] {
	return suggestions.flatMap((suggestion, index) =>
		suggestion.locationId
			? [
					{
						id: `suggestion-${index}`,
						locationId: suggestion.locationId,
						startsAt: suggestion.startsAt,
						endsAt: suggestion.endsAt,
						title: suggestion.conflict ? labels.conflict : labels.free,
						tone: suggestion.conflict ? ('conflict' as const) : ('suggestion' as const)
					}
				]
			: []
	);
}
