import { describe, expect, test } from 'vitest';
import { ConflictError } from '#lib/api/errors.ts';
import type { LocationLike } from '#lib/venues/tree.ts';
import { columnFor, columnsOf, locationOptions } from './columns.ts';
import {
	addDays,
	dayLabel,
	defaultDay,
	eventDays,
	fromWall,
	gridBounds,
	groupBy,
	isDay,
	movedPeriod,
	overlapsInTime,
	timeRange
} from './days.ts';
import { conflictingSlots, findConflicts, slotsOverlap } from './overlap.ts';

const PARIS = 'Europe/Paris';
const nodes: LocationLike[] = [
	{ id: 'f', type: 'floor', name: 'RDC', position: 0, active: true },
	{ id: 'r', type: 'room', name: 'Salle', position: 0, parentId: 'f', active: true },
	{ id: 'b1', type: 'booth', name: 'Stand 1', position: 0, parentId: 'r', active: true },
	{ id: 'b2', type: 'booth', name: 'Stand 2', position: 1, parentId: 'r', active: true },
	{ id: 'r2', type: 'room', name: 'Atelier', position: 1, parentId: 'f', active: false }
];
const slot = (id: string, locationId: string, from: string, to: string, exclusive = true) => ({
	id,
	locationId,
	startsAt: `2027-03-27T${from}:00+01:00`,
	endsAt: `2027-03-27T${to}:00+01:00`,
	exclusive
});

describe('jours', () => {
	test('liste les jours dans le fuseau de l’évènement, sans le jour d’une fin à minuit', () => {
		const event = { startsAt: '2027-03-26T18:00:00+01:00', endsAt: '2027-03-29T00:00:00+02:00' };
		expect(eventDays(event, PARIS)).toEqual(['2027-03-26', '2027-03-27', '2027-03-28']);
		expect(eventDays(event, 'Asia/Tokyo')).toEqual(['2027-03-27', '2027-03-28', '2027-03-29']);
	});

	test('jour par défaut : premier avant, courant pendant, dernier après', () => {
		const days = ['2027-03-26', '2027-03-27'];
		expect(defaultDay(days, new Date('2027-01-01T00:00:00Z'), PARIS)).toBe('2027-03-26');
		// 23 h 30 UTC le 26 = 0 h 30 le 27 à Paris.
		expect(defaultDay(days, new Date('2027-03-26T23:30:00Z'), PARIS)).toBe('2027-03-27');
		expect(defaultDay(days, new Date('2027-05-01T00:00:00Z'), PARIS)).toBe('2027-03-27');
	});

	test('reconnaît un jour valide et change de mois', () => {
		expect(isDay('2027-02-30')).toBe(false);
		expect(isDay('2027-02-28')).toBe(true);
		expect(addDays('2027-02-28', 1)).toBe('2027-03-01');
		expect(dayLabel('2027-03-27', 'fr')).toBe('samedi 27 mars 2027');
	});

	test('plage horaire, signalée si elle passe minuit', () => {
		expect(
			timeRange(
				{ startsAt: '2027-03-27T10:00:00+01:00', endsAt: '2027-03-27T12:30:00+01:00' },
				PARIS
			)
		).toBe('10:00–12:30');
		expect(
			timeRange(
				{ startsAt: '2027-03-27T22:00:00+01:00', endsAt: '2027-03-28T01:00:00+01:00' },
				PARIS,
				'+1 j'
			)
		).toBe('22:00–01:00 (+1 j)');
	});

	test('heure au mur vers instant, changement d’heure compris', () => {
		expect(fromWall('2027-03-27T10:00', PARIS)).toBe('2027-03-27T10:00:00+01:00');
		expect(fromWall('2027-03-28T02:30', PARIS)).toBeUndefined();
		expect(fromWall('2027-10-31T02:30', PARIS)).toBe('2027-10-31T02:30:00+02:00');
	});

	test('déplacement : une borne inchangée garde son occurrence, l’heure inexistante est refusée', () => {
		const night = { startsAt: '2027-10-31T02:30:00+01:00', endsAt: '2027-10-31T04:00:00+01:00' };
		expect(movedPeriod(night, '2027-10-31T02:30', '2027-10-31T05:00', PARIS)).toEqual({
			startsAt: night.startsAt,
			endsAt: '2027-10-31T05:00:00+01:00'
		});
		expect(movedPeriod(night, '2027-03-28T02:30', '2027-03-28T04:00', PARIS)).toBeUndefined();
	});

	test('bornes de la frise, jusqu’après minuit', () => {
		expect(gridBounds([], PARIS, '2027-03-27')).toEqual({ min: '08:00', max: '20:00' });
		expect(
			gridBounds(
				[
					{ startsAt: '2027-03-27T07:30:00+01:00', endsAt: '2027-03-27T09:00:00+01:00' },
					{ startsAt: '2027-03-27T22:00:00+01:00', endsAt: '2027-03-28T01:30:00+01:00' }
				],
				PARIS,
				'2027-03-27'
			)
		).toEqual({ min: '07:00', max: '26:00' });
	});

	test('regroupe en gardant l’ordre', () => {
		expect(groupBy(['b1', 'a1', 'b2'], (item) => item.charAt(0))).toEqual([
			['b', ['b1', 'b2']],
			['a', ['a1']]
		]);
	});
});

describe('chevauchement (PROG-R2)', () => {
	test('adjacents : non ; même emplacement : oui ; emplacements frères : non', () => {
		const a = slot('a', 'b1', '10:00', '12:00');
		expect(overlapsInTime(a, slot('b', 'b1', '12:00', '13:00'))).toBe(false);
		expect(slotsOverlap(a, slot('b', 'b1', '11:00', '13:00'), nodes)).toBe(true);
		expect(slotsOverlap(a, slot('b', 'b2', '11:00', '13:00'), nodes)).toBe(false);
	});

	test('un ancêtre ne gêne que s’il occupe tout son emplacement', () => {
		const booth = slot('a', 'b1', '10:00', '12:00');
		expect(slotsOverlap(booth, slot('b', 'f', '09:00', '18:00', true), nodes)).toBe(true);
		expect(slotsOverlap(booth, slot('b', 'f', '09:00', '18:00', false), nodes)).toBe(false);
		// L'option du sous-emplacement ne compte pas.
		expect(slotsOverlap(slot('b', 'r', '09:00', '18:00', false), booth, nodes)).toBe(false);
	});

	test('ignore le créneau modifié et une période vide', () => {
		const slots = [slot('a', 'b1', '10:00', '12:00'), slot('b', 'b1', '12:00', '14:00')];
		const moved = slot('x', 'b1', '11:00', '13:00');
		expect(findConflicts(moved, slots, nodes, 'a').map(({ id }) => id)).toEqual(['b']);
		expect(findConflicts(slot('x', 'b1', '13:00', '11:00'), slots, nodes)).toEqual([]);
	});

	test('lit les créneaux nommés par un refus, à la racine du corps', () => {
		const conflict = { id: 'a', locationId: 'b1', startsAt: 's', endsAt: 'e' };
		const refusal = new ConflictError(409, { conflicts: [conflict, { id: 1 }] }, 'slot_overlap');
		expect(conflictingSlots(refusal)).toEqual([conflict]);
		expect(conflictingSlots(new ConflictError(409, {}, 'slot_filled'))).toBeUndefined();
	});
});

describe('colonnes', () => {
	test('arbre à plat ; un emplacement désactivé n’apparaît que s’il porte un créneau', () => {
		expect(columnsOf(nodes, []).map(({ id }) => id)).toEqual(['f', 'r', 'b1', 'b2']);
		expect(columnsOf(nodes, [{ locationId: 'r2' }]).map(({ id }) => id)).toContain('r2');
		expect(columnsOf(nodes, [])[2]).toMatchObject({ parents: 'RDC › Salle', level: 3 });
	});

	test('repli, sous-arbre et emplacements utilisés', () => {
		const collapsed = columnsOf(nodes, [{ locationId: 'b2' }], { collapsed: new Set(['r']) });
		expect(collapsed.map(({ id }) => id)).toEqual(['f', 'r']);
		expect(columnFor(nodes, collapsed, 'b2')).toBe('r');
		expect(columnFor(nodes, [], 'b2')).toBeUndefined();
		expect(columnsOf(nodes, [], { root: 'r' }).map(({ id }) => id)).toEqual(['r', 'b1', 'b2']);
		expect(
			columnsOf(nodes, [{ locationId: 'b2' }], { usedOnly: true }).map(({ id }) => id)
		).toEqual(['b2']);
	});

	test('options : actifs seulement, plus l’emplacement courant', () => {
		expect(locationOptions(nodes).map(({ label }) => label)).toEqual([
			'RDC',
			'RDC › Salle',
			'RDC › Salle › Stand 1',
			'RDC › Salle › Stand 2'
		]);
		expect(locationOptions(nodes, 'r2')).toHaveLength(5);
	});
});
