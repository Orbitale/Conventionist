import { beforeAll, describe, expect, it } from 'vitest';
import { ConflictError, ValidationError } from '#lib/api/errors.ts';
import { setupI18n } from '#lib/i18n/index.ts';
import { choiceInput, defaultChoice } from '#lib/schedule/impact.ts';
import { conflictNumber, eventErrorText, forForm, violationText } from './errors.ts';
import { currentSectionPage, EVENT_SECTIONS } from './sections.ts';

beforeAll(async () => {
	await setupI18n('fr');
});

describe('messages de refus', () => {
	const conflict = (code: string, extra = {}) => new ConflictError(409, { ...extra }, code);
	it('explique un conflit avec sa donnée', () => {
		const error = conflict('capacity_below_taken', { seatsTaken: 4 });
		expect(eventErrorText(error)).toContain('(4)');
		expect(conflictNumber(error, 'seatsTaken')).toBe(4);
	});
	it('nomme et compte ce qui bloque', () => {
		const error = conflict('has_dependents', {
			blockers: [
				{ code: 'time_slots', objectType: 'time_slot', label: '3', count: 3 },
				{ code: 'displayed_maps', objectType: 'map', label: '1', count: 1 }
			]
		});
		expect(eventErrorText(error)).toContain('3 créneaux du programme ; 1 plan affiché');
	});
	it('traduit les violations du domaine et celles de Symfony', () => {
		expect(violationText('range.invalid', '')).toBe('La fin doit être après le début.');
		expect(violationText('de1e3db3-5ed4-4941-aae4-59f3667cc3a3', 'slug.invalid')).toContain(
			'tirets'
		);
		expect(violationText('c1051bb4-d103-4f74-8988-acbcafc7fdc3', 'Blank')).toBe(
			'Ce champ est obligatoire.'
		);
		expect(violationText('inconnu.total', 'x y')).toBeUndefined();
	});
	it('rend un conflit métier comme erreur générale de formulaire', () => {
		const prepared = forForm(conflict('slug_taken'));
		expect(prepared).toBeInstanceOf(ValidationError);
		expect((prepared as ValidationError).violations[0]?.message).toContain('déjà prise');
	});
});

describe('pages d’une section', () => {
	it('retient la page la plus précise', () => {
		const pages = EVENT_SECTIONS.settings;
		expect(currentSectionPage(pages, '/settings')).toBe('/settings');
		expect(currentSectionPage(pages, '/settings/dates')).toBe('/settings/dates');
		expect(currentSectionPage(pages, '/schedule')).toBeUndefined();
	});
});

describe('conséquences d’un déplacement', () => {
	it('décale les créneaux bénévoles par défaut et n’envoie le motif que si l’on prévient', () => {
		const choice = defaultChoice({
			linkedShifts: [{ shiftId: 's1' }, { shiftId: 's2' }]
		} as unknown as Parameters<typeof defaultChoice>[0]);
		expect(choiceInput({ ...choice, reason: ' Travaux ' })).toEqual({
			linkedShifts: [
				{ shiftId: 's1', action: 'shift' },
				{ shiftId: 's2', action: 'shift' }
			],
			notify: true,
			reason: 'Travaux'
		});
		expect(choiceInput({ ...choice, notify: false, reason: 'Travaux' }).reason).toBeNull();
	});
});
