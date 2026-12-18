import { expect, test } from 'vitest';
import { attendance, fillRate, isActive } from './registrations.ts';

test('les totaux ignorent les inscriptions annulées et comptent des personnes', () => {
	expect(
		attendance([
			{ status: 'confirmed', partySize: 3, attended: true },
			{ status: 'pending', partySize: 2, attended: false },
			{ status: 'cancelled', partySize: 5, attended: false },
			{ status: 'cancelled_by_organizer', partySize: 1, attended: true }
		])
	).toEqual({ registrations: 2, seats: 5, present: 3 });
	expect(isActive({ status: 'cancelled_by_organizer' })).toBe(false);
});

test('la part occupée est bornée, et absente sans jauge', () => {
	expect(fillRate({ seatsTaken: 5, capacity: 20 })).toBe(25);
	expect(fillRate({ seatsTaken: 25, capacity: 20 })).toBe(100);
	expect(fillRate({ seatsTaken: 0, capacity: 0 })).toBe(100);
	expect(fillRate({ seatsTaken: 5, capacity: null })).toBeUndefined();
});
