/**
 * Suggestions de créneaux d'une proposition (FS PROP-04, PROP-08) : créneaux « proposables »
 * cochés et plages libres. Elles ne réservent rien. Fonctions pures.
 */
import type { ProposalSuggestionInput } from '#lib/api/generated/model/proposalSuggestionInput.ts';
import type { MyProposal, ProposableSlot } from '#lib/account/types.ts';
import { wallDay } from '#lib/account/when.ts';
import { draftOf, resolveRange, type RangeDraft, type RangeProblem } from '#lib/site/ranges.ts';

export const MAX_SUGGESTIONS = 10;

export type FreeSuggestion = RangeDraft & { locationId: string };
export type Suggestions = { slotIds: string[]; ranges: FreeSuggestion[] };

export const NO_SUGGESTION: Suggestions = { slotIds: [], ranges: [] };

export const suggestionCount = ({ slotIds, ranges }: Suggestions): number =>
	slotIds.length + ranges.length;

export type SuggestionProblem = RangeProblem | 'tooMany' | 'outside';

type Bounds = { startsAt: string; endsAt: string; timezone: string };

export function toSuggestions(
	value: Suggestions,
	event: Bounds
): { suggestions: ProposalSuggestionInput[]; problem?: SuggestionProblem } {
	const suggestions: ProposalSuggestionInput[] = value.slotIds.map((timeSlotId) => ({
		timeSlotId
	}));
	if (suggestionCount(value) > MAX_SUGGESTIONS) return { suggestions, problem: 'tooMany' };
	for (const draft of value.ranges) {
		const resolved = resolveRange(draft, event.timezone);
		if (typeof resolved === 'string') return { suggestions, problem: resolved };
		if (
			Date.parse(resolved.startsAt) < Date.parse(event.startsAt) ||
			Date.parse(resolved.endsAt) > Date.parse(event.endsAt)
		) {
			return { suggestions, problem: 'outside' };
		}
		suggestions.push({ ...resolved, locationId: draft.locationId || null });
	}
	return { suggestions };
}

export function suggestionsOf(
	proposal: Pick<MyProposal, 'suggestions'>,
	timeZone: string
): Suggestions {
	return {
		slotIds: proposal.suggestions.flatMap(({ timeSlotId }) => (timeSlotId ? [timeSlotId] : [])),
		ranges: proposal.suggestions
			.filter(({ timeSlotId }) => !timeSlotId)
			.map((suggestion, index) => ({
				...draftOf(suggestion, `saved-${index}`, timeZone),
				locationId: suggestion.locationId ?? ''
			}))
	};
}

/** Créneaux déjà suggérés mais absents de la liste (pris depuis, propositions closes) : à garder. */
export function withSuggestedSlots(
	slots: readonly ProposableSlot[],
	proposal: Pick<MyProposal, 'suggestions'>
): ProposableSlot[] {
	const known = new Set(slots.map(({ id }) => id));
	const missing = proposal.suggestions.flatMap((suggestion) =>
		suggestion.timeSlotId && !known.has(suggestion.timeSlotId)
			? [
					{
						id: suggestion.timeSlotId,
						startsAt: suggestion.startsAt,
						endsAt: suggestion.endsAt,
						locationId: suggestion.locationId ?? '',
						locationFullName: suggestion.locationFullName ?? ''
					} as ProposableSlot
				]
			: []
	);
	return [...slots, ...missing];
}

export function slotsByDay(
	slots: readonly ProposableSlot[]
): { day: string; slots: ProposableSlot[] }[] {
	const days = new Map<string, ProposableSlot[]>();
	const sorted = [...slots].sort(
		(a, b) =>
			Date.parse(a.startsAt) - Date.parse(b.startsAt) ||
			a.locationFullName.localeCompare(b.locationFullName)
	);
	for (const slot of sorted) {
		const day = wallDay(slot.startsAt);
		days.set(day, [...(days.get(day) ?? []), slot]);
	}
	return [...days].map(([day, daySlots]) => ({ day, slots: daySlots }));
}
