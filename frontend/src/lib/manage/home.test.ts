import { describe, expect, it } from 'vitest';
import { homeTodos, isCurrent } from './home.ts';

const event = (overrides = {}) => ({
	id: 'e1',
	name: 'Festival',
	status: 'published' as const,
	finished: false,
	schedulePublished: true,
	pendingProposals: 0,
	openRequests: 0,
	pendingVolunteers: 0,
	understaffedShifts: 0,
	...overrides
});
const team = (overrides = {}) => ({
	'@id': '/api/volunteer-teams/t1',
	'@type': 'MyVolunteerTeam',
	id: 't1',
	name: 'Accueil',
	color: '#0f62fe',
	eventId: 'e2',
	eventName: 'Salon',
	eventStatus: 'published' as const,
	finished: false,
	startsAt: '2027-03-06T10:00:00+01:00',
	endsAt: '2027-03-07T18:00:00+01:00',
	timezone: 'Europe/Paris',
	understaffedShifts: 2,
	pendingWishes: 0,
	...overrides
});

describe('accueil de l’organisation', () => {
	it('ne liste que ce qui attend une action, avec le lien où la faire', () => {
		expect(homeTodos([event()], [])).toEqual([]);
		expect(
			homeTodos([event({ pendingProposals: 3, openRequests: 1, pendingVolunteers: 2 })], [])[0]
				?.actions
		).toEqual([
			{
				label: 'events.pending.pendingProposals',
				count: 3,
				to: '/manage/events/e1/proposals'
			},
			{ label: 'events.pending.openRequests', count: 1, to: '/manage/events/e1' },
			{
				label: 'events.pending.pendingVolunteers',
				count: 2,
				to: '/manage/events/e1/volunteers/people'
			}
		]);
	});

	it('rappelle la mise en ligne d’un brouillon puis celle du programme', () => {
		const labels = (overrides: object) =>
			homeTodos([event(overrides)], []).flatMap(({ actions }) => actions.map(({ label }) => label));
		expect(labels({ status: 'draft', schedulePublished: false })).toEqual([
			'manage.home.publishEvent'
		]);
		expect(labels({ schedulePublished: false })).toEqual(['manage.home.publishSchedule']);
	});

	it('ignore les évènements terminés ou archivés', () => {
		expect(isCurrent(event({ finished: true }))).toBe(false);
		expect(homeTodos([event({ status: 'archived', pendingProposals: 1 })], [])).toEqual([]);
		expect(homeTodos([], [team({ finished: true })])).toEqual([]);
	});

	it('ne compte pas deux fois l’équipe d’un évènement déjà géré', () => {
		expect(homeTodos([], [team()])[0]?.actions[0]?.to).toBe('/manage/events/e2/volunteers');
		expect(homeTodos([event({ id: 'e2' })], [team()])).toEqual([]);
	});
});
