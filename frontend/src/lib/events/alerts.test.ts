import { describe, expect, it } from 'vitest';
import { alertLinks } from './alerts.ts';

describe('alertes du tableau de bord (EVT-03, EVT-10)', () => {
	it('mène au créneau en manque, ou aux deux séances de l’animateur, jamais à la personne', () => {
		expect(
			alertLinks({ subjects: [{ type: 'shift', id: 's1', label: 'Buvette' }] }, '/manage/events/e')
		).toEqual([{ to: '/manage/events/e/volunteers/shifts/s1', label: 'Buvette' }]);
		expect(
			alertLinks(
				{
					subjects: [
						{ type: 'user', id: 'u', label: 'Camille' },
						{ type: 'session', id: 'a', label: 'Jeu' },
						{ type: 'session', id: 'b', label: 'Atelier' }
					]
				},
				'/manage/events/e'
			).map(({ to }) => to)
		).toEqual(['/manage/events/e/schedule/sessions/a', '/manage/events/e/schedule/sessions/b']);
	});
});
