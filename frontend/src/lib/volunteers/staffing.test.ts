import { beforeAll, describe, expect, test } from 'vitest';
import { ConflictError } from '#lib/api/errors.ts';
import { setupI18n } from '#lib/i18n/index.ts';
import { axisOf, positionOn } from './axis.ts';
import { blockersOf, clashesOf } from './errors.ts';
import { needErrors } from './need.ts';
import { postOptions } from './options.ts';
import { currentVolunteerSection } from './sections.ts';
import {
	coverageMatrix,
	coverageOf,
	fitOf,
	isAvailable,
	lanes,
	mergeSlices,
	neighbours,
	phaseOf,
	planningDays,
	rankPeople,
	rankShifts,
	staffingDays,
	tally,
	understaffed
} from './staffing.ts';
import type { AcceptedPerson, Post, Shift, Team } from './types.ts';

const PARIS = 'Europe/Paris';
const NOW = new Date('2027-06-12T12:00:00+02:00');
const at = (time: string, day = '12') => `2027-06-${day}T${time}:00+02:00`;
const range = (from: string, to: string, day = '12') => ({
	startsAt: at(from, day),
	endsAt: at(to, day)
});
const shift = (id: string, from: string, to: string, extra: Partial<Shift> = {}) =>
	({
		id,
		postId: 'bar',
		postName: 'Buvette',
		minVolunteers: 2,
		maxVolunteers: 3,
		filled: 0,
		...range(from, to),
		...extra
	}) as Shift;
const person = (id: string, extra: Partial<AcceptedPerson> = {}) =>
	({
		id,
		name: id,
		availabilities: [],
		assignments: [],
		wishes: [],
		contactReadable: false,
		...extra
	}) as unknown as AcceptedPerson;
const busy = (shiftId: string, from: string, to: string, status = 'assigned') =>
	({ id: `a-${shiftId}`, shiftId, postName: 'Accueil', status, ...range(from, to) }) as never;

describe('couverture (BENO-04)', () => {
	test('un surplus ne masque pas un trou, un créneau terminé ne compte plus', () => {
		const result = tally(
			[
				shift('fini', '09:00', '11:00'),
				shift('plein', '13:00', '15:00', { filled: 3 }),
				shift('trou', '15:00', '18:00', { filled: 1 })
			],
			NOW
		);
		expect(result).toEqual({
			shifts: 2,
			needed: 4,
			covered: 3,
			missing: 1,
			hoursToFill: 3,
			over: 1
		});
	});

	test('les seuils : manque, suffisant, complet, sans plafond', () => {
		const need = { minVolunteers: 2, maxVolunteers: 3 };
		expect(coverageOf({ ...need, filled: 1 })).toBe('understaffed');
		expect(coverageOf({ ...need, filled: 2 })).toBe('sufficient');
		expect(coverageOf({ ...need, filled: 3 })).toBe('full');
		expect(coverageOf({ minVolunteers: 2, maxVolunteers: null, filled: 9 })).toBe('sufficient');
	});

	test('les manques sont rangés par heure puis par ampleur', () => {
		const list = understaffed(
			[
				shift('tard', '16:00', '17:00'),
				shift('petit', '13:00', '14:00', { filled: 1 }),
				shift('grand', '13:00', '14:00'),
				shift('pourvu', '13:00', '14:00', { filled: 2 }),
				shift('fini', '09:00', '10:00')
			],
			NOW
		);
		expect(list.map(({ id }) => id)).toEqual(['grand', 'petit', 'tard']);
	});

	const teams = [{ id: 't1', name: 'Bar' }] as Team[];
	const posts = [
		{ id: 'bar', name: 'Buvette', teamId: 't1', freeLocation: 'Cour' },
		{ id: 'door', name: 'Entrée', locationId: 'hall', locationFullName: 'RDC › Hall' },
		{ id: 'free', name: 'Volant' }
	] as Post[];
	const matrixBy = (grouping: 'team' | 'place' | 'post') =>
		coverageMatrix(
			{
				teams,
				posts,
				shifts: [
					shift('1', '13:00', '15:00', { teamId: 't1' }),
					shift('2', '13:00', '15:00', { postId: 'door', postName: 'Entrée', filled: 2 }),
					shift('3', '22:00', '23:30', {
						postId: 'free',
						postName: 'Volant',
						...range('22:00', '23:30', '13')
					})
				]
			},
			{
				grouping,
				days: ['2027-06-12', '2027-06-13'],
				timeZone: PARIS,
				now: NOW,
				labels: { noTeam: 'Sans équipe', noPlace: 'Sans lieu' }
			}
		);

	test('par équipe : les postes sans équipe en dernier, totaux par jour', () => {
		const matrix = matrixBy('team');
		expect(matrix.rows.map(({ label }) => label)).toEqual(['Bar', 'Sans équipe']);
		expect(matrix.rows[1]?.cells.map(({ missing }) => missing)).toEqual([0, 2]);
		expect(matrix.totals.map(({ missing }) => missing)).toEqual([2, 2]);
		expect(matrix.total.needed).toBe(6);
	});

	test('par lieu : emplacement du plan, texte libre, puis sans lieu', () => {
		expect(matrixBy('place').rows.map(({ label }) => label)).toEqual([
			'Cour',
			'RDC › Hall',
			'Sans lieu'
		]);
		expect(matrixBy('post').rows).toHaveLength(3);
	});

	test('les tranches voisines identiques sont réunies', () => {
		const slices = ['13:00', '13:30', '14:00', '15:00'].map((time, index) => ({
			startsAt: at(time),
			needed: 2,
			filled: index === 2 ? 1 : 2
		}));
		expect(mergeSlices(slices).map(({ endsAt }) => Date.parse(endsAt))).toEqual(
			['14:00', '14:30', '15:30'].map((time) => Date.parse(at(time)))
		);
	});
});

describe('jours', () => {
	const event = { startsAt: at('09:00', '12'), endsAt: at('18:00', '13') };
	test('le montage et le démontage qui portent un créneau s’ajoutent', () => {
		expect(staffingDays(event, [range('10:00', '12:00', '10')], PARIS)).toEqual([
			'2027-06-10',
			'2027-06-12',
			'2027-06-13'
		]);
		expect(planningDays(event, PARIS, 1)).toEqual([
			'2027-06-11',
			'2027-06-12',
			'2027-06-13',
			'2027-06-14'
		]);
	});
});

describe('affecter (BENO-07)', () => {
	const target = shift('cible', '14:00', '16:00');

	test('disponibilités jointives réunies ; aucune déclarée = rien ne s’y oppose', () => {
		expect(isAvailable([], target)).toBe(true);
		expect(isAvailable([range('15:00', '18:00'), range('13:00', '15:00')], target)).toBe(true);
		expect(isAvailable([range('13:00', '14:30'), range('15:00', '18:00')], target)).toBe(false);
	});

	test('un conflit bloque ; un créneau contigu ou une absence, non', () => {
		expect(
			fitOf(person('a', { assignments: [busy('x', '15:00', '17:00')] }), target)
		).toMatchObject({ verdict: 'blocked', hours: 2 });
		expect(fitOf(person('b', { assignments: [busy('x', '16:00', '17:00')] }), target).verdict).toBe(
			'ready'
		);
		expect(
			fitOf(person('c', { assignments: [busy('x', '15:00', '17:00', 'absent')] }), target)
		).toMatchObject({ verdict: 'ready', hours: 0 });
	});

	test('l’ordre : souhait, disponible, non précisé, hors disponibilités, conflit', () => {
		const people = [
			person('conflit', { assignments: [busy('x', '15:00', '17:00')] }),
			person('hors', { availabilities: [range('09:00', '10:00')] }),
			person('vide'),
			person('dispo', { availabilities: [range('13:00', '18:00')] }),
			person('souhait', { wishes: [{ status: 'pending', shiftId: 'cible' } as never] }),
			person('déjà', { assignments: [busy('cible', '14:00', '16:00')] })
		];
		expect(rankPeople(people, target).map(({ person: { id } }) => id)).toEqual([
			'souhait',
			'dispo',
			'vide',
			'hors',
			'conflit'
		]);
	});

	test('créneaux possibles : ni complets, ni passés, ni en conflit ; les manques d’abord', () => {
		const ranked = rankShifts(
			person('a', { assignments: [busy('x', '18:00', '20:00')] }),
			[
				shift('pourvu', '13:00', '14:00', { filled: 2 }),
				shift('manque', '15:00', '16:00'),
				shift('complet', '13:00', '14:00', { filled: 3 }),
				shift('conflit', '19:00', '21:00'),
				shift('passé', '08:00', '09:00')
			],
			NOW
		);
		expect(ranked.map((entry) => entry.shift.id)).toEqual(['manque', 'pourvu']);
	});

	test('créneaux voisins d’une plage : même poste, ceux qui se recoupent d’abord', () => {
		const list = [
			shift('loin', '20:00', '21:00'),
			shift('autre', '14:00', '15:00', { postId: 'door' }),
			shift('proche', '13:00', '15:00'),
			shift('demain', '14:00', '15:00', range('14:00', '15:00', '13'))
		];
		const near = neighbours({ postId: 'bar', ...range('14:00', '16:00') }, list, PARIS);
		expect(near.map(({ id }) => id)).toEqual(['proche', 'loin']);
	});
});

describe('jour J (BENO-10)', () => {
	test.each([
		['assigned', '11:30', '13:00', 'late'],
		['assigned', '12:20', '13:00', 'expected'],
		['assigned', '15:00', '16:00', 'upcoming'],
		['present', '11:00', '13:00', 'present'],
		['present', '10:00', '11:30', 'overdue'],
		['absent', '10:00', '11:30', 'closed']
	])('%s de %s à %s : %s', (status, from, to, phase) => {
		expect(phaseOf({ status, ...range(from, to) }, NOW)).toBe(phase);
	});
});

describe('frise', () => {
	test('l’axe suit les créneaux et prolonge une nuit', () => {
		const night = { startsAt: at('20:00'), endsAt: at('02:00', '13') };
		const axis = axisOf([range('18:00', '19:00'), night], PARIS, '2027-06-12');
		expect(axis).toEqual({ start: 18, end: 26 });
		expect(positionOn(axis, night, PARIS, '2027-06-12')).toEqual({ left: 25, width: 75 });
		// Vu du lendemain, seule la fin de nuit apparaît.
		expect(axisOf([night], PARIS, '2027-06-13')).toEqual({ start: 0, end: 6 });
	});

	test('deux créneaux qui se recoupent occupent deux lignes', () => {
		const placed = lanes([
			range('10:00', '12:00'),
			range('11:00', '13:00'),
			range('12:00', '14:00')
		]);
		expect(placed.map(({ lane }) => lane)).toEqual([0, 1, 0]);
	});
});

describe('divers', () => {
	beforeAll(() => setupI18n('fr'));

	test('la page courante de l’onglet', () => {
		expect(currentVolunteerSection('/volunteers')).toBe('/volunteers');
		expect(currentVolunteerSection('/volunteers/people/12')).toBe('/volunteers/people');
		expect(currentVolunteerSection('/volunteers/shifts/12/edit')).toBe('/volunteers/planning');
		expect(currentVolunteerSection('/volunteers/posts/new')).toBe('/volunteers/teams');
	});

	test('postes regroupés sous leur équipe', () => {
		const options = postOptions(
			[{ id: 'a', name: 'Volant' } as Post, { id: 'b', name: 'Bar', teamId: 't' } as Post],
			[{ id: 't', name: 'Buvette' } as Team]
		);
		expect(options).toEqual([
			{ value: 'b', label: 'Buvette — Bar' },
			{ value: 'a', label: 'Volant' }
		]);
	});

	test('besoin : entiers, maximum au moins égal au minimum', () => {
		expect(needErrors({ minVolunteers: 2, maxVolunteers: null })).toEqual({});
		expect(needErrors({ minVolunteers: 2, maxVolunteers: 1 }).maxVolunteers).toBeDefined();
		expect(needErrors({ minVolunteers: null, maxVolunteers: null }).minVolunteers).toBeDefined();
	});

	test('un conflit nomme les affectations et ce qui bloque', () => {
		const clash = { volunteerName: 'Alix', postName: 'Bar', ...range('10:00', '12:00') };
		expect(
			clashesOf(
				new ConflictError(
					409,
					{ code: 'assignment_overlap', conflicts: [clash, null] },
					'assignment_overlap'
				)
			)
		).toEqual([clash]);
		expect(
			blockersOf(
				new ConflictError(
					409,
					{
						code: 'has_dependents',
						blockers: [{ label: 'Créneau' }],
						hiddenCount: 2
					},
					'has_dependents'
				)
			)
		).toEqual({ labels: ['Créneau'], hidden: 2 });
	});
});
