import { describe, expect, it } from 'vitest';
import {
	isoOffsetLabel,
	isValidTimeZone,
	occurrencesOf,
	offsetMinutes,
	parseLocalInput,
	resolveZoned,
	toEventIso,
	toLocalInput
} from './event-time.ts';

const PARIS = 'Europe/Paris';
const at = (value: string) => parseLocalInput(value)!;

describe("heures dans le fuseau de l'évènement (FS RT-01)", () => {
	it('convertit une heure locale ordinaire, quel que soit le fuseau de l’appareil', () => {
		expect(resolveZoned(at('2027-03-27T14:00'), PARIS)).toEqual({
			kind: 'ok',
			iso: '2027-03-27T14:00:00+01:00'
		});
		expect(resolveZoned(at('2027-07-14T09:30'), PARIS)).toEqual({
			kind: 'ok',
			iso: '2027-07-14T09:30:00+02:00'
		});
		expect(resolveZoned(at('2027-03-27T14:00'), 'America/Montreal')).toEqual({
			kind: 'ok',
			iso: '2027-03-27T14:00:00-04:00'
		});
		expect(resolveZoned(at('2027-01-01T00:00'), 'Asia/Kolkata')).toEqual({
			kind: 'ok',
			iso: '2027-01-01T00:00:00+05:30'
		});
	});

	it("refuse une heure inexistante (passage à l'heure d'été : 28 mars 2027, 2 h → 3 h)", () => {
		expect(resolveZoned(at('2027-03-28T02:30'), PARIS)).toEqual({ kind: 'nonexistent' });
		expect(resolveZoned(at('2027-03-28T01:59'), PARIS)).toMatchObject({ kind: 'ok' });
		expect(resolveZoned(at('2027-03-28T03:00'), PARIS)).toEqual({
			kind: 'ok',
			iso: '2027-03-28T03:00:00+02:00'
		});
	});

	it("demande de choisir pour une heure ambiguë (retour à l'heure d'hiver : 31 octobre 2027)", () => {
		expect(resolveZoned(at('2027-10-31T02:30'), PARIS)).toEqual({
			kind: 'ambiguous',
			options: ['2027-10-31T02:30:00+02:00', '2027-10-31T02:30:00+01:00']
		});
		expect(resolveZoned(at('2027-10-31T03:00'), PARIS)).toEqual({
			kind: 'ok',
			iso: '2027-10-31T03:00:00+01:00'
		});
	});

	it('les deux occurrences d’une heure ambiguë sont séparées d’une heure réelle', () => {
		const result = resolveZoned(at('2027-10-31T02:30'), PARIS);
		if (result.kind !== 'ambiguous') throw new Error('attendu : ambiguë');
		const [first, second] = result.options.map((iso) => new Date(iso).getTime());
		expect(second! - first!).toBe(3_600_000);
	});

	it('retrouve les deux occurrences d’un instant déjà choisi', () => {
		const both = ['2027-10-31T02:30:00+02:00', '2027-10-31T02:30:00+01:00'];
		expect(occurrencesOf('2027-10-31T01:30:00Z', PARIS)).toEqual(both);
		expect(occurrencesOf(both[0]!, PARIS)).toEqual(both);
		expect(occurrencesOf('2027-10-31T03:00:00+01:00', PARIS)).toBeUndefined();
		expect(occurrencesOf('', PARIS)).toBeUndefined();
	});

	it('affiche un instant dans le fuseau de l’évènement et le réécrit à l’identique', () => {
		expect(toLocalInput('2027-03-27T13:00:00Z', PARIS)).toBe('2027-03-27T14:00');
		expect(toLocalInput('2027-10-31T02:30:00+01:00', PARIS)).toBe('2027-10-31T02:30');
		expect(toLocalInput('', PARIS)).toBe('');
		expect(toLocalInput('pas une date', PARIS)).toBe('');
		expect(toEventIso(new Date('2027-03-27T13:00:00Z'), PARIS)).toBe('2027-03-27T14:00:00+01:00');
		expect(toEventIso(new Date('2027-10-31T00:30:00Z'), PARIS)).toBe('2027-10-31T02:30:00+02:00');
		expect(toEventIso(new Date('2027-10-31T01:30:00Z'), PARIS)).toBe('2027-10-31T02:30:00+01:00');
	});

	it('calcule le décalage en vigueur', () => {
		expect(offsetMinutes(new Date('2027-01-15T12:00:00Z'), PARIS)).toBe(60);
		expect(offsetMinutes(new Date('2027-07-15T12:00:00Z'), PARIS)).toBe(120);
		expect(offsetMinutes(new Date('2027-07-15T12:00:00Z'), 'UTC')).toBe(0);
		expect(offsetMinutes(new Date('2027-01-15T12:00:00Z'), 'America/St_Johns')).toBe(-210);
	});

	it('valide la saisie du champ', () => {
		expect(parseLocalInput('2027-03-27T14:00')).toEqual({
			year: 2027,
			month: 3,
			day: 27,
			hour: 14,
			minute: 0
		});
		expect(parseLocalInput('2027-02-30T10:00')).toBeUndefined();
		expect(parseLocalInput('2027-03-27T24:00')).toBeUndefined();
		expect(parseLocalInput('2027-03-27')).toBeUndefined();
		expect(parseLocalInput('')).toBeUndefined();
	});

	it('reconnaît un fuseau et lit le décalage écrit', () => {
		expect(isValidTimeZone(PARIS)).toBe(true);
		expect(isValidTimeZone('Mars/Olympus')).toBe(false);
		expect(isoOffsetLabel('2027-10-31T02:30:00+02:00')).toBe('UTC+02:00');
		expect(isoOffsetLabel('2027-10-31T02:30:00Z')).toBe('UTC');
	});
});
