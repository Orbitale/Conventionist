import { describe, expect, it } from 'vitest';
import { shortBoothLabel, slotLabel } from './slotLabel.ts';

describe('slotLabel (BR-050, Q-36)', () => {
	it('names the booth and the period in the shared date format', () => {
		expect(
			slotLabel(
				{
					booth_label: 'CPC - RDC - Hall - Table 1',
					starts_at: '2027-03-25T09:00:00',
					ends_at: '2027-03-25T11:00:00'
				},
				'en'
			)
		).toBe('CPC - RDC - Hall - Table 1 (Mar 25, 2027, 9:00 – 11:00 AM)');
	});

	it('shortens a booth label to its room and booth (Q-18)', () => {
		expect(shortBoothLabel('CPC - RDC - Hall - Table 1')).toBe('Hall - Table 1');
		expect(shortBoothLabel('Table')).toBe('Table');
	});
});
