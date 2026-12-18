import { describe, expect, it } from 'vitest';
import {
	adminItemUrl,
	adminPath,
	adminUrl,
	idQueryTarget,
	legacyAdminTarget,
	unlocalizedAdminPath
} from './paths.ts';

describe('back-office paths', () => {
	it('prefixes the locale (ADM-001)', () => {
		expect(adminPath('en')).toBe('/en/admin');
		expect(adminPath('xx', '/events')).toBe('/fr/admin/events');
		expect(unlocalizedAdminPath('/fr/admin/venues/list')).toBe('/admin/venues/list');
	});

	it('builds SvelteAdmin crud URLs', () => {
		expect(adminUrl('fr', 'events')).toBe('/fr/admin/events/list');
		expect(adminUrl('en', 'venues', 'edit', { id: 'abc' })).toBe('/en/admin/venues/edit/abc');
		// The id is a path segment (encoded), the other parameters stay in the query string.
		expect(adminUrl('fr', 'venues', 'view', { id: 'a/b c', tab: 'x' })).toBe(
			'/fr/admin/venues/view/a%2Fb%20c?tab=x'
		);
		expect(adminUrl('fr', 'time-slots', 'new', { event: 'e1' })).toBe(
			'/fr/admin/time-slots/new?event=e1'
		);
		expect(adminItemUrl('fr', 'venues', 'edit')).toBe('/fr/admin/venues/edit/:id');
		expect(adminUrl('en', 'time-slots', 'new', { event: '', other: null })).toBe(
			'/en/admin/time-slots/new'
		);
	});

	it('maps the URLs of the earlier admin to the new routes', () => {
		expect(legacyAdminTarget('/fr/admin/venues')).toBe('/fr/admin/venues/list');
		const id = '322c94a8-ab40-41c6-b272-d605d03e068f';
		expect(legacyAdminTarget(`/en/admin/events/${id}`)).toBe(`/en/admin/events/view/${id}`);
		expect(legacyAdminTarget(`/en/admin/events/${id}/edit`)).toBe(`/en/admin/events/edit/${id}`);
		// Unknown segments are not ids (404).
		expect(legacyAdminTarget('/en/admin/events/foo-bar')).toBeNull();
		expect(legacyAdminTarget('/en/admin/events/e1/edit')).toBeNull();
		expect(legacyAdminTarget('/en/admin/time-slots/new')).toBeNull();
		expect(legacyAdminTarget('/en/admin/time-slots/list')).toBeNull();
		expect(legacyAdminTarget('/en/admin/calendar/e1')).toBeNull();
		expect(legacyAdminTarget('/en/admin/nope/e1')).toBeNull();
		// SA-06: words are operations (unknown ones are 404), not legacy ids.
		expect(legacyAdminTarget('/en/admin/venues/delete')).toBeNull();
		expect(legacyAdminTarget('/en/admin/venues/nope')).toBeNull();
		expect(legacyAdminTarget('/en/admin')).toBeNull();
	});

	it('redirects the transitional `?id=` URLs to the id in the path', () => {
		const target = (url: string) => idQueryTarget(new URL(url, 'http://localhost'));
		expect(target('/fr/admin/venues/edit?id=v1')).toBe('/fr/admin/venues/edit/v1');
		expect(target('/en/admin/venues/view?id=v1&tab=map')).toBe('/en/admin/venues/view/v1?tab=map');
		expect(target('/en/admin/venues/list?id=v1')).toBeNull();
		expect(target('/en/admin/venues/view')).toBeNull();
		expect(target('/en/admin/nope/view?id=v1')).toBeNull();
	});
});
