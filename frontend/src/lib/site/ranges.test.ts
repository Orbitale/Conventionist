import { describe, expect, it } from 'vitest';
import { errorFromResponse } from '#lib/api/errors.ts';
import { conflictId } from './errors.ts';
import { tokenFromHash } from './link-token.ts';
import {
	ambiguousTimes,
	draftOf,
	editRange,
	endsNextDay,
	resolveRange,
	volunteerDays
} from './ranges.ts';
import { toWishes } from './volunteer-form.ts';

const PARIS = 'Europe/Paris';

describe('plages horaires proposées (BEN-03)', () => {
	it('donne des instants avec le décalage de l’évènement', () => {
		expect(resolveRange({ day: '2027-03-06', from: '09:30', to: '12:00' }, PARIS)).toEqual({
			startsAt: '2027-03-06T09:30:00+01:00',
			endsAt: '2027-03-06T12:00:00+01:00'
		});
	});

	it('une fin avant le début est le lendemain, y compris au changement d’heure', () => {
		expect(endsNextDay({ from: '22:00', to: '02:00' })).toBe(true);
		expect(resolveRange({ day: '2027-03-27', from: '22:00', to: '04:00' }, PARIS)).toEqual({
			startsAt: '2027-03-27T22:00:00+01:00',
			endsAt: '2027-03-28T04:00:00+02:00'
		});
	});

	it('signale ce qui manque ou n’existe pas', () => {
		expect(resolveRange({ day: '', from: '10:00', to: '11:00' }, PARIS)).toBe('incomplete');
		expect(resolveRange({ day: '2027-03-06', from: '10:00', to: '' }, PARIS)).toBe('incomplete');
		expect(resolveRange({ day: '2027-03-06', from: '10:00', to: '10:00' }, PARIS)).toBe('empty');
		expect(resolveRange({ day: '2027-03-28', from: '02:30', to: '05:00' }, PARIS)).toBe('time');
		expect(
			resolveRange(
				{ day: '2027-03-06', from: '10:00', to: '11:00' },
				PARIS,
				new Date('2027-03-06T10:00:00Z')
			)
		).toBe('past');
	});

	it('relit une plage enregistrée', () => {
		const range = { startsAt: '2027-03-06T22:00:00+01:00', endsAt: '2027-03-07T01:00:00+01:00' };
		const draft = draftOf(range, 'k', PARIS);
		expect(draft).toEqual({ key: 'k', day: '2027-03-06', from: '22:00', to: '01:00' });
		expect(resolveRange(draft, PARIS)).toEqual(range);
	});

	describe('heure répétée au passage à l’heure d’hiver (RT-01)', () => {
		const night = { day: '2027-10-31', from: '01:00', to: '02:30' };

		it('demande laquelle, puis donne l’instant choisi', () => {
			expect(ambiguousTimes(night, PARIS)).toEqual({
				to: ['2027-10-31T02:30:00+02:00', '2027-10-31T02:30:00+01:00']
			});
			expect(resolveRange(night, PARIS)).toBe('ambiguous');
			expect(resolveRange({ ...night, toOccurrence: 0 }, PARIS)).toMatchObject({
				endsAt: '2027-10-31T02:30:00+02:00'
			});
			expect(resolveRange({ ...night, toOccurrence: 1 }, PARIS)).toMatchObject({
				endsAt: '2027-10-31T02:30:00+01:00'
			});
		});

		it('refuse une fin avant le début', () => {
			const range = { day: '2027-10-31', from: '02:15', to: '02:45' };
			expect(resolveRange({ ...range, fromOccurrence: 1, toOccurrence: 0 }, PARIS)).toBe('order');
			expect(resolveRange({ ...range, fromOccurrence: 0, toOccurrence: 1 }, PARIS)).toEqual({
				startsAt: '2027-10-31T02:15:00+02:00',
				endsAt: '2027-10-31T02:45:00+01:00'
			});
		});

		it('relit l’occurrence enregistrée, et l’oublie quand l’heure change', () => {
			const saved = {
				startsAt: '2027-10-31T02:15:00+01:00',
				endsAt: '2027-10-31T05:00:00+01:00'
			};
			const draft = draftOf(saved, 'k', PARIS);
			expect(draft).toMatchObject({ from: '02:15', fromOccurrence: 1 });
			expect(resolveRange(draft, PARIS)).toEqual(saved);
			expect(editRange(draft, { from: '02:20' })).not.toHaveProperty('fromOccurrence');
			expect(editRange(draft, { to: '06:00' })).toHaveProperty('fromOccurrence', 1);
		});
	});

	it('propose montage et démontage, jamais un jour passé', () => {
		const days = ['2027-03-06', '2027-03-07'];
		expect(
			volunteerDays(days, new Date('2027-01-01T00:00:00Z'), PARIS).map(({ day }) => day)
		).toEqual(['2027-03-04', '2027-03-05', '2027-03-06', '2027-03-07', '2027-03-08', '2027-03-09']);
		expect(volunteerDays(days, new Date('2027-03-07T09:00:00Z'), PARIS)).toEqual([
			{ day: '2027-03-07', phase: 'event' },
			{ day: '2027-03-08', phase: 'after' },
			{ day: '2027-03-09', phase: 'after' }
		]);
	});
});

describe('horaires proposés à un poste (BEN-01)', () => {
	it('joint la précision seulement si elle est remplie', () => {
		const range = { key: 'a', day: '2027-03-06', from: '10:00', to: '11:00' };
		const wishes = {
			p1: {
				shiftIds: ['s1'],
				ranges: [
					{ ...range, comment: '  Plutôt debout ' },
					{ ...range, comment: ' ' }
				]
			}
		};
		const sent = toWishes(wishes, PARIS, new Date('2027-01-01T00:00:00Z'));
		expect(sent[0]).toEqual({ postId: 'p1', shiftId: 's1' });
		expect(sent[1]).toMatchObject({ postId: 'p1', comment: 'Plutôt debout' });
		expect(sent[2]).not.toHaveProperty('comment');
	});
});

describe('objet déjà existant cité par un refus (INS-02, BEN-05)', () => {
	it('se lit seulement pour le code attendu', () => {
		const error = errorFromResponse(409, { code: 'already_applied', volunteerId: 'v1' });
		expect(conflictId(error, 'already_applied', 'volunteerId')).toBe('v1');
		expect(conflictId(error, 'already_registered', 'volunteerId')).toBeUndefined();
		expect(conflictId(error, 'already_applied', 'registrationId')).toBeUndefined();
		expect(conflictId(new Error('x'), 'already_applied', 'volunteerId')).toBeUndefined();
	});
});

describe('jeton d’un lien signé (SEC-17)', () => {
	it('se lit dans le fragment', () => {
		expect(tokenFromHash('#token=abc.DEF-1_2')).toBe('abc.DEF-1_2');
		expect(tokenFromHash('#token=')).toBeUndefined();
		expect(tokenFromHash('')).toBeUndefined();
	});
});
