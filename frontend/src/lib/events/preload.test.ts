import { beforeEach, describe, expect, it, vi } from 'vitest';
import { upcoming } from './upcoming.ts';

const event = (id: string, start: string, end: string) => ({ id, startsAt: start, endsAt: end });
const listMyEvents = vi.hoisted(() => vi.fn());
vi.mock('#lib/api/generated/endpoints/event/event.ts', async (original) => ({
	...(await original<object>()),
	listMyEvents,
	getEvent: (id: string) =>
		id === 'illisible'
			? Promise.reject(new Error('404'))
			: Promise.resolve({
					status: 200,
					data: {
						id,
						venueId: `lieu-${id}`,
						timezone: 'Europe/Paris',
						startsAt: '2999-06-12T10:00:00+02:00',
						endsAt: '2999-06-12T18:00:00+02:00'
					}
				})
}));
vi.mock('#lib/api/generated/endpoints/schedule/schedule.ts', async (original) => ({
	...(await original<object>()),
	listEventSessions: () =>
		Promise.resolve({
			status: 200,
			data: {
				totalItems: 90,
				member: Array.from({ length: 90 }, (_item, index) => ({ id: `s${index}`, access: 'free' }))
			}
		})
}));

const { default: lists } = await import('./preload.ts');

describe('préchargement des évènements gérés (HL-05)', () => {
	beforeEach(() => listMyEvents.mockReset());
	const plan = (ids: string[]) => {
		const member = ids.map((id) => ({
			...event(id, '2999-06-12T10:00:00+02:00', '2999-06-12T18:00:00+02:00'),
			status: 'draft'
		}));
		listMyEvents.mockResolvedValue({ status: 200, data: { totalItems: ids.length, member } });
		return lists[0]!.plan(undefined, ({ run }) => run());
	};

	it('garde les évènements non terminés, le plus proche d’abord', () => {
		const list = [
			event('loin', '2027-09-01T10:00:00Z', '2027-09-02T10:00:00Z'),
			event('fini', '2027-01-01T10:00:00Z', '2027-01-02T10:00:00Z'),
			event('en cours', '2027-06-01T10:00:00Z', '2027-06-05T10:00:00Z')
		];
		expect(upcoming(list, Date.parse('2027-06-03T10:00:00Z')).map(({ id }) => id)).toEqual([
			'en cours',
			'loin'
		]);
	});

	it('prévoit CHAQUE évènement, sans s’arrêter à cinq ni à un évènement illisible', async () => {
		const calls = await plan(['a', 'b', 'c', 'illisible', 'd', 'e', 'f', 'g']);
		expect(calls.filter(({ operationId }) => operationId === 'getEventContext')).toHaveLength(7);
	});

	it('borne le détail des séances pour laisser de la place au bénévolat', async () => {
		const calls = await plan(['a', 'b', 'c', 'd', 'e', 'f', 'g']);
		const details = calls.filter(({ operationId }) => operationId === 'getSession');
		expect(details.length).toBeGreaterThan(90);
		expect(calls.length).toBeLessThanOrEqual(200);
		// Les données de tous les évènements passent avant le détail des séances.
		expect(calls.findIndex(({ operationId }) => operationId === 'getSession')).toBe(
			calls.length - details.length
		);
	});
});
