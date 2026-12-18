import { describe, expect, it } from 'vitest';
import type {
	ProposalForManagerJsonld,
	ProposalSuggestionViewJsonld
} from '#lib/api/generated/model/index.ts';
import { canDecide, remainingSessions, suggestionItems } from './rules.ts';

describe('décisions sur une proposition (PROP-07)', () => {
	it('ne place qu’une proposition retenue ou déjà placée', () => {
		expect(canDecide('place', 'submitted')).toBe(false);
		expect(canDecide('place', 'shortlisted')).toBe(true);
		expect(canDecide('place', 'placed')).toBe(true);
	});
	it('ne remet en attente qu’une proposition refusée', () => {
		expect(canDecide('reopen', 'declined')).toBe(true);
		expect(canDecide('reopen', 'withdrawn')).toBe(false);
		expect(canDecide('decline', 'placed')).toBe(false);
	});
	it('compte les séances restant à placer sans les annulées ni passer sous zéro', () => {
		const proposal = (desiredSessionCount: number, statuses: string[]) =>
			({
				desiredSessionCount,
				sessions: statuses.map((status) => ({ status }))
			}) as unknown as ProposalForManagerJsonld;
		expect(remainingSessions(proposal(3, ['planned', 'cancelled']))).toBe(2);
		expect(remainingSessions(proposal(1, ['planned', 'planned']))).toBe(0);
	});
});

describe('suggestions superposées à la frise (PROP-08)', () => {
	const at = { startsAt: '2027-06-12T08:00:00+00:00', endsAt: '2027-06-12T10:00:00+00:00' };
	const labels = { free: 'Suggestion', conflict: 'Occupé' };
	it('écarte celles sans emplacement et signale les conflits', () => {
		const items = suggestionItems(
			[
				{ ...at, locationId: 'a', conflict: false },
				{ ...at, locationId: null, conflict: false },
				{ ...at, locationId: 'b', conflict: true }
			] as unknown as ProposalSuggestionViewJsonld[],
			labels
		);
		expect(items.map(({ locationId, tone, title }) => [locationId, tone, title])).toEqual([
			['a', 'suggestion', 'Suggestion'],
			['b', 'conflict', 'Occupé']
		]);
		expect(new Set(items.map(({ id }) => id)).size).toBe(2);
	});
});
