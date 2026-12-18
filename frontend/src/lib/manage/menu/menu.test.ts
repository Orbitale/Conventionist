import { describe, expect, it } from 'vitest';
import { MOCK_ACCOUNTS, MOCK_EVENT_ID } from '#lib/session/mock-accounts.ts';
import { can, type Right } from '#lib/session/rights.ts';
import { activeRoute, isActive, visibleNav, type NavItem } from '#lib/ui/shell/nav.ts';
import { eventTabs, manageMenu } from './index.ts';

const items: NavItem[] = [
	{ label: 'instance', route: '/manage/instance', right: 'instance', order: 30 },
	{ label: 'home', route: '/manage', order: 0, exact: true },
	{ label: 'venues', route: '/manage/venues', right: 'venues', order: 10 },
	{ label: 'events', route: '/manage/events', right: 'events', order: 20 }
];

const as = (role: keyof typeof MOCK_ACCOUNTS) => (right: Right) => can(MOCK_ACCOUNTS[role], right);

describe('menu agrégé et filtré par droit (FS CPT-09)', () => {
	it('agrège les fragments du dossier, triés', () => {
		const menu = manageMenu();
		expect(menu.map((item) => item.route)).toContain('/manage');
		expect(menu.map((item) => item.order)).toEqual(
			[...menu.map((item) => item.order)].sort((a, b) => a - b)
		);
	});

	it('ne montre que ce que le compte peut faire', () => {
		const labels = (role: keyof typeof MOCK_ACCOUNTS) =>
			visibleNav(items, as(role)).map((item) => item.label);

		expect(labels('superAdmin')).toEqual(['home', 'venues', 'events', 'instance']);
		expect(labels('admin')).toEqual(['home', 'venues', 'events']);
		expect(labels('eventManager')).toEqual(['home', 'events']);
		expect(labels('venueManager')).toEqual(['home', 'venues']);
		expect(labels('teamLead')).toEqual(['home', 'events']);
		expect(labels('participant')).toEqual(['home']);
	});

	it('une seule entrée active : la plus précise', () => {
		expect(activeRoute(items, '/manage/venues/123/maps')).toBe('/manage/venues');
		expect(activeRoute(items, '/manage')).toBe('/manage');
		expect(activeRoute(items, '/manage/_kit')).toBeUndefined();
		expect(isActive({ route: '/manage/events' }, '/manage/eventsx')).toBe(false);
	});

	it('les onglets d’un évènement exigent par défaut de gérer CET évènement', () => {
		const root = `/manage/events/${MOCK_EVENT_ID}`;
		const routes = eventTabs(MOCK_EVENT_ID, as('eventManager')).map((tab) => tab.route);
		expect(routes).toContain(root);
		expect(routes.every((route) => route.startsWith(root))).toBe(true);
		expect(eventTabs(MOCK_EVENT_ID, as('participant'))).toEqual([]);
	});
});
