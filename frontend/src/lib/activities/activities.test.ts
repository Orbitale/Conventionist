import { describe, expect, it } from 'vitest';
import { ValidationError } from '#lib/api/errors.ts';
import type { MyProposal, ProposableSlot } from '#lib/account/types.ts';
import {
	activityProblems,
	changesPublicFields,
	EMPTY_ACTIVITY,
	toActivityInput
} from './activity.ts';
import { attendanceTotals, inCheckWindow } from './attendance.ts';
import { parseDraft } from './draft.ts';
import { locationOptions } from './offer.ts';
import {
	canEdit,
	canWithdraw,
	countProblem,
	emptyProposal,
	flattenActivityErrors,
	NEW_ACTIVITY,
	toSubmitInput
} from './proposal.ts';
import { registrationSummary } from './session-text.ts';
import { slotsByDay, suggestionsOf, toSuggestions, withSuggestedSlots } from './suggestions.ts';

const EVENT = {
	startsAt: '2027-06-12T09:00:00+02:00',
	endsAt: '2027-06-13T18:00:00+02:00',
	timezone: 'Europe/Paris'
};
const range = (day: string, from: string, to: string, locationId = '') => ({
	key: `${day}${from}`,
	day,
	from,
	to,
	locationId
});
const slot = (id: string, startsAt: string, locationFullName = 'Salle') =>
	({
		id,
		startsAt,
		endsAt: startsAt.replace('T1', 'T2'),
		locationId: `l-${id}`,
		locationFullName
	}) as ProposableSlot;

describe('fiche d’activité (PROP-02)', () => {
	const valid = { ...EMPTY_ACTIVITY, name: ' Donjon ', type: 'role_playing_game' };
	it('n’exige que le nom et le type', () => {
		expect(activityProblems(EMPTY_ACTIVITY)).toEqual({
			name: 'nameRequired',
			type: 'typeRequired'
		});
		expect(activityProblems(valid)).toEqual({});
	});
	it('vérifie les nombres', () => {
		expect(
			activityProblems({
				...valid,
				usualDurationMinutes: 2,
				minParticipants: 1.5,
				maxParticipants: 4
			})
		).toEqual({ usualDurationMinutes: 'duration', minParticipants: 'participants' });
		expect(activityProblems({ ...valid, minParticipants: 5, maxParticipants: 4 })).toEqual({
			maxParticipants: 'maxBelowMin'
		});
	});
	it('envoie `null` pour ce qui est vide', () => {
		expect(toActivityInput(valid)).toMatchObject({
			name: 'Donjon',
			description: null,
			audience: null
		});
	});
	it('seuls les champs publics demandent une relecture (PROP-14)', () => {
		expect(changesPublicFields(valid, { ...valid, specialNeeds: 'Une prise' })).toBe(false);
		expect(changesPublicFields(valid, { ...valid, name: 'Donjon' })).toBe(false);
		expect(changesPublicFields(valid, { ...valid, audience: 'Adultes' })).toBe(true);
	});
});

describe('suggestions de créneaux (PROP-04)', () => {
	it('mêle créneaux cochés et plages libres', () => {
		expect(
			toSuggestions(
				{ slotIds: ['s1'], ranges: [range('2027-06-12', '14:00', '16:00', 'l1')] },
				EVENT
			)
		).toEqual({
			suggestions: [
				{ timeSlotId: 's1' },
				{
					startsAt: '2027-06-12T14:00:00+02:00',
					endsAt: '2027-06-12T16:00:00+02:00',
					locationId: 'l1'
				}
			]
		});
	});
	it('refuse une plage incomplète, hors de l’évènement, ou trop de suggestions', () => {
		const problem = (ranges: ReturnType<typeof range>[], slotIds: string[] = []) =>
			toSuggestions({ slotIds, ranges }, EVENT).problem;
		expect(problem([range('2027-06-12', '14:00', '')])).toBe('incomplete');
		expect(problem([range('2027-06-12', '08:00', '10:00')])).toBe('outside');
		expect(problem([range('2027-06-13', '17:00', '19:00')])).toBe('outside');
		expect(
			problem(
				[],
				Array.from({ length: 11 }, (_, index) => `s${index}`)
			)
		).toBe('tooMany');
	});
	it('se relit depuis une proposition enregistrée', () => {
		const saved = {
			suggestions: [
				{
					timeSlotId: 's1',
					startsAt: '2027-06-12T10:00:00+02:00',
					endsAt: '2027-06-12T12:00:00+02:00',
					locationId: 'l1',
					locationFullName: 'Salle'
				},
				{
					timeSlotId: null,
					startsAt: '2027-06-13T10:00:00+02:00',
					endsAt: '2027-06-13T12:00:00+02:00',
					locationId: null
				}
			]
		} as unknown as MyProposal;
		const value = suggestionsOf(saved, EVENT.timezone);
		expect(value.slotIds).toEqual(['s1']);
		expect(value.ranges[0]).toMatchObject({ day: '2027-06-13', from: '10:00', to: '12:00' });
		// Le créneau suggéré a disparu de l'offre : il reste visible et décochable.
		expect(withSuggestedSlots([], saved).map(({ id }) => id)).toEqual(['s1']);
	});
	it('range les créneaux par jour', () => {
		const days = slotsByDay([
			slot('b', '2027-06-13T10:00:00+02:00'),
			slot('a', '2027-06-12T14:00:00+02:00', 'B'),
			slot('c', '2027-06-12T14:00:00+02:00', 'A')
		]);
		expect(days.map(({ day, slots }) => [day, slots.map(({ id }) => id)])).toEqual([
			['2027-06-12', ['c', 'a']],
			['2027-06-13', ['b']]
		]);
	});
	it('complète les emplacements publics par ceux des créneaux', () => {
		expect(
			locationOptions([{ id: 'l-a', fullName: 'Salle A' }], [slot('a', ''), slot('b', '', 'B')])
		).toEqual([
			{ id: 'l-a', name: 'Salle A' },
			{ id: 'l-b', name: 'B' }
		]);
	});
});

describe('proposition', () => {
	it('envoie une activité existante OU une nouvelle', () => {
		expect(toSubmitInput({ ...emptyProposal('a1'), message: ' ' }, [])).toEqual({
			activityId: 'a1',
			desiredSessionCount: 1,
			suggestions: [],
			message: null
		});
		const created = toSubmitInput(
			{ ...emptyProposal(NEW_ACTIVITY), name: 'Quiz', type: 'other' },
			[]
		);
		expect(created).not.toHaveProperty('activityId');
		expect(created.newActivity?.name).toBe('Quiz');
	});
	it('remonte les erreurs de la nouvelle activité sous le bon champ', () => {
		const flat = flattenActivityErrors(
			new ValidationError(422, {
				violations: [{ propertyPath: 'newActivity.name', code: 'x', message: 'x' }]
			})
		) as ValidationError;
		expect(flat.violations[0]?.propertyPath).toBe('name');
	});
	it('borne le nombre de séances', () => {
		expect([null, 0, 1.5, 51].map(countProblem)).toEqual([true, true, true, true]);
		expect([1, 50].map(countProblem)).toEqual([false, false]);
	});
	it('ne se modifie qu’avant l’étude, se retire avant le placement', () => {
		const proposal = (status: string, eventAvailable = true) =>
			({ status, eventAvailable }) as MyProposal;
		expect(canEdit(proposal('submitted'))).toBe(true);
		expect(canEdit(proposal('submitted', false))).toBe(false);
		expect(canEdit(proposal('shortlisted'))).toBe(false);
		expect(canWithdraw(proposal('shortlisted'))).toBe(true);
		expect(canWithdraw(proposal('placed'))).toBe(false);
	});
	it('un brouillon expire après 7 jours et un contenu illisible est ignoré', () => {
		const raw = JSON.stringify({ slug: 'x', savedAt: 0, values: {} });
		const day = 24 * 60 * 60 * 1000;
		expect(parseDraft(raw, 6 * day)?.slug).toBe('x');
		expect(parseDraft(raw, 7 * day)).toBeUndefined();
		expect(parseDraft('{', 0)).toBeUndefined();
		expect(parseDraft(null, 0)).toBeUndefined();
	});
});

describe('ma séance (PROP-10, PROP-11)', () => {
	it('compte les personnes, pas les inscriptions, sans les annulées', () => {
		expect(
			attendanceTotals([
				{ status: 'confirmed', partySize: 3, attended: true },
				{ status: 'pending', partySize: 2, attended: false },
				{ status: 'cancelled', partySize: 9, attended: false }
			])
		).toEqual({ registrations: 2, people: 5, present: 3 });
	});
	it('le pointage des bénévoles s’ouvre à ± 2 h', () => {
		const shift = { startsAt: '2027-06-12T10:00:00+02:00', endsAt: '2027-06-12T12:00:00+02:00' };
		const at = (time: string) => inCheckWindow(shift, new Date(`2027-06-12T${time}:00+02:00`));
		expect([at('07:59'), at('08:00'), at('14:00'), at('14:01')]).toEqual([
			false,
			true,
			true,
			false
		]);
	});
	it('résume l’état des inscriptions', () => {
		const t = (key: string) => key;
		const base = { access: 'registration', seatsTaken: 2, registrationsOpen: true } as const;
		expect(registrationSummary({ ...base, access: 'free', capacity: null }, t)).toBe(
			'activities.session.free'
		);
		expect(registrationSummary({ ...base, capacity: null }, t)).toBe(
			'activities.session.seatsUnlimited · activities.session.open'
		);
		expect(registrationSummary({ ...base, capacity: 0, registrationsOpen: false }, t)).toBe(
			'activities.session.seats · activities.session.closed'
		);
	});
});
