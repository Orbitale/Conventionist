import { get } from 'svelte/store';
import { describe, expect, it } from 'vitest';
import { t, tn } from '#lib/i18n/index.ts';
import { blockersReason, joinList, keptItemsLines } from './blockers.ts';

describe('deletion blockers and kept layout items (Q-13, Q-23)', () => {
	it('joins lists in French', () => {
		expect(joinList([], get(t))).toBe('');
		expect(joinList(['a'], get(t))).toBe('a');
		expect(joinList(['a', 'b', 'c'], get(t))).toBe('a, b et c');
	});

	it('says what still uses an item, with plural forms', () => {
		expect(
			blockersReason(
				[
					{ kind: 'scheduled_activity', count: 3 },
					{ kind: 'time_slot', count: 1 },
					{ kind: 'room', count: 0 }
				],
				get(t),
				get(tn)
			)
		).toBe('il est encore utilisé par 3 activités programmées et 1 créneau horaire.');
		expect(blockersReason([], get(t), get(tn))).toBeNull();
		expect(blockersReason(undefined, get(t), get(tn))).toBeNull();
	});

	it('describes the kept items', () => {
		expect(
			keptItemsLines(
				[
					{
						kind: 'floor',
						id: 'f1',
						name: 'RDC',
						label: 'CPC - RDC',
						reason: 'used_by_time_slots',
						time_slots_count: 4
					}
				],
				get(tn)
			)
		).toEqual(['CPC - RDC (utilisé par 4 créneaux horaires)']);
	});
});
