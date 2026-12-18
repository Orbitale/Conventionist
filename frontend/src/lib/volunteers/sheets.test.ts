import { describe, expect, it } from 'vitest';
import { printable, sheetDays, sheetPosts, sheetsOf } from './sheets.ts';
import type { Assignment } from './types.ts';

const PARIS = 'Europe/Paris';
const item = (person: string, post: string, start: string, end: string, status = 'assigned') =>
	({
		id: `${person}-${post}-${start}`,
		shiftId: `${post}-${start}`,
		postId: post,
		postName: post,
		volunteerId: person,
		volunteerName: person,
		startsAt: start,
		endsAt: end,
		status
	}) as unknown as Assignment;

const items = printable([
	item('Zoé', 'Entrée', '2027-06-12T10:00:00+02:00', '2027-06-12T12:00:00+02:00'),
	item('Alix', 'Entrée', '2027-06-12T10:00:00+02:00', '2027-06-12T12:00:00+02:00'),
	// Commence le 12 à Paris, finit le 13.
	item('Alix', 'Buvette', '2027-06-12T21:00:00Z', '2027-06-12T23:00:00Z'),
	item('Zoé', 'Buvette', '2027-06-13T10:00:00+02:00', '2027-06-13T12:00:00+02:00'),
	item('Zoé', 'Vestiaire', '2027-06-14T10:00:00+02:00', '2027-06-14T12:00:00+02:00', 'removed')
]);
const all = { mode: 'post', day: '', postId: '' } as const;
const titles = (filter: Parameters<typeof sheetsOf>[1]) =>
	sheetsOf(items, filter, PARIS, 'fr').map(({ title }) => title);

describe('feuilles de pointage (BENO-12)', () => {
	it('propose les jours et postes qui ont une affectation en vigueur', () => {
		expect(sheetDays(items, PARIS)).toEqual(['2027-06-12', '2027-06-13']);
		expect(sheetPosts(items).map(({ name }) => name)).toEqual(['Buvette', 'Entrée']);
	});

	it('une feuille par créneau, limitée au jour et au poste choisis', () => {
		expect(titles(all)).toHaveLength(3);
		expect(titles({ ...all, day: '2027-06-12' })).toHaveLength(2);
		const only = sheetsOf(items, { ...all, day: '2027-06-12', postId: 'Entrée' }, PARIS, 'fr');
		expect(only).toHaveLength(1);
		expect(only[0]?.items.map(({ volunteerName }) => volunteerName)).toEqual(['Alix', 'Zoé']);
	});

	it('une feuille par personne, triée par nom', () => {
		expect(titles({ ...all, mode: 'volunteer' })).toEqual(['Alix', 'Zoé']);
		expect(titles({ ...all, mode: 'volunteer', day: '2027-06-13' })).toEqual(['Zoé']);
	});
});
