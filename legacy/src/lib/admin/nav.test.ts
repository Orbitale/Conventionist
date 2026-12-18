import { describe, expect, it } from 'vitest';
import { ADMIN_NAV, isActive, itemHref, visibleNav } from './nav.ts';

describe('admin navigation', () => {
	it('hides the administration section from non-admins', () => {
		const titles = (admin: boolean) => visibleNav(admin).map((section) => section.title);
		expect(titles(true)).toContain('labels.administration');
		expect(titles(false)).not.toContain('labels.administration');
	});

	it('hides the users section in the local targets (D-4)', () => {
		const hrefs = (web: boolean) =>
			visibleNav(true, web).flatMap((section) => section.items.map((item) => item.href));
		expect(hrefs(true)).toContain('/admin/users');
		expect(hrefs(false)).not.toContain('/admin/users');
	});

	it('makes every section available', () => {
		expect(ADMIN_NAV.flatMap((s) => s.items).every((item) => item.available)).toBe(true);
	});

	it('lists every legacy section', () => {
		expect(ADMIN_NAV.flatMap((s) => s.items).map((i) => i.href)).toEqual([
			'/admin',
			'/admin/events',
			'/admin/calendar',
			'/admin/venues',
			'/admin/floors',
			'/admin/rooms',
			'/admin/booths',
			'/admin/activities',
			'/admin/time-slots',
			'/admin/scheduled-activities',
			// Volunteer management (docs/VOLUNTEERS.md C.4), not in the legacy menu.
			'/admin/volunteering',
			'/admin/volunteers',
			'/admin/volunteer-teams',
			'/admin/volunteer-posts',
			'/admin/volunteer-shifts',
			'/admin/users'
		]);
	});

	it('links to the localised back office (ADM-001, SPEC D-5)', () => {
		expect(itemHref(ADMIN_NAV[0].items[0], 'en')).toBe('/en/admin');
		expect(itemHref(ADMIN_NAV[2].items[0], 'fr')).toBe('/fr/admin/venues/list');
		expect(itemHref(ADMIN_NAV[1].items[1], 'fr')).toBe('/fr/admin/calendar');
		expect(itemHref(ADMIN_NAV[2].items[0], 'de')).toBe('/fr/admin/venues/list');
	});

	it('marks the current section as active', () => {
		const venues = ADMIN_NAV[2].items[0];
		expect(isActive(venues, '/fr/admin/venues/edit')).toBe(true);
		expect(isActive(venues, '/en/admin/venues')).toBe(true);
		expect(isActive(venues, '/fr/admin/venuesX')).toBe(false);
		expect(isActive(venues, '/admin/venues')).toBe(false);
		expect(isActive(ADMIN_NAV[0].items[0], '/fr/admin/venues')).toBe(false);
		expect(isActive(ADMIN_NAV[0].items[0], '/fr/admin')).toBe(true);
	});
});
