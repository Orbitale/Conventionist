import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { ADMIN, createDemoDatabase, DEMO, OTHER, OWNER, type TestDatabase } from './db/testing.ts';
import { entityPageStatus, isEntityPagePath, isMissingEntityPage } from './missing-page.ts';

describe('QUIRKS-1 Q-04: entity pages of unknown entities answer 404', () => {
	let db: TestDatabase;
	beforeEach(async () => {
		db = await createDemoDatabase();
	});
	afterEach(() => db.close());

	const missing = (path: string, loggedIn = false) =>
		isMissingEntityPage(db, new URL(path, 'http://localhost'), loggedIn);

	it('recognises entity pages without the database', () => {
		expect(isEntityPagePath('/event/tdc')).toBe(true);
		expect(isEntityPagePath('/inscription/creneau/x')).toBe(true);
		expect(isEntityPagePath('/fr/admin/events/edit/x')).toBe(true);
		expect(isEntityPagePath('/fr/admin/events/edit')).toBe(false);
		expect(isEntityPagePath('/fr/admin/calendar/x')).toBe(true);
		expect(isEntityPagePath('/fr/admin/events/list')).toBe(false);
		expect(isEntityPagePath('/fr')).toBe(false);
		expect(isEntityPagePath('/fr/admin/events')).toBe(false);
		expect(isEntityPagePath('/event')).toBe(false);
	});

	it('public event pages: published slugs only', async () => {
		expect(await missing('/event/tdc')).toBe(false);
		expect(await missing('/evenement/tdc/')).toBe(false);
		expect(await missing('/event/nope')).toBe(true);
		expect(await missing('/event/%E0%A4%A')).toBe(true);
		await db.run("UPDATE events SET is_published = 0 WHERE slug = 'tdc'");
		expect(await missing('/event/tdc')).toBe(true);
	});

	it('proposal and registration pages', async () => {
		expect(await missing(`/register/slot/${DEMO.slots.s0900}`)).toBe(false);
		expect(await missing(`/inscription/creneau/${DEMO.slots.s0900}`)).toBe(false);
		expect(await missing('/register/slot/nope')).toBe(true);
		expect(await missing(`/register/activity/${DEMO.schedules.accepted}`)).toBe(false);
		expect(await missing(`/inscription/activite/${DEMO.schedules.accepted}`)).toBe(false);
		// Proposals are never public (F-18).
		expect(await missing(`/register/activity/${DEMO.schedules.jeuPending}`)).toBe(true);
		expect(await missing('/register/activity/nope')).toBe(true);
	});

	it('back office: only for logged-in users, view/edit of any crud', async () => {
		const unknown = '00000000-0000-4000-8000-0000000000ff';
		expect(await missing(`/fr/admin/events/view/${unknown}`, false)).toBe(false);
		expect(await missing(`/fr/admin/events/view/${unknown}`, true)).toBe(true);
		expect(await missing(`/en/admin/events/edit/${DEMO.events.tdc}`, true)).toBe(false);
		expect(await missing(`/en/admin/time-slots/view/${DEMO.slots.s0900}`, true)).toBe(false);
		expect(await missing(`/en/admin/time-slots/edit/${unknown}`, true)).toBe(true);
		expect(await missing(`/en/admin/calendar/${DEMO.events.tdc}`, true)).toBe(false);
		expect(await missing(`/en/admin/calendar/${unknown}`, true)).toBe(true);
		expect(await missing('/en/admin/venues/new', true)).toBe(false);
		expect(await missing('/en/admin/venues/list', true)).toBe(false);
		expect(await missing(`/en/admin/unknown-section/view/${unknown}`, true)).toBe(false);
		expect(await missing(`/en/admin/users/view/${unknown}`, true)).toBe(true);
	});

	it('SA-03: back-office pages of entities the user may not see answer 403', async () => {
		const status = (path: string, user: typeof ADMIN | null) =>
			entityPageStatus(db, new URL(path, 'http://localhost'), user);
		const unknown = '00000000-0000-4000-8000-0000000000ff';
		// The visitor did not create TDC: forbidden (and not "missing").
		expect(await status(`/en/admin/events/view/${DEMO.events.tdc}`, OWNER)).toBe(403);
		expect(await status(`/fr/admin/events/edit/${DEMO.events.tdc}`, OWNER)).toBe(403);
		// The calendar of a non-owned event is "not found", as in the legacy app.
		expect(await status(`/en/admin/calendar/${DEMO.events.tdc}`, OWNER)).toBe(404);
		expect(await status(`/en/admin/users/view/${DEMO.users.unvalidated}`, OWNER)).toBe(403);
		// Its creator and the administrators see it.
		expect(await status(`/en/admin/events/view/${DEMO.events.tdc}`, OTHER)).toBe(200);
		expect(await status(`/en/admin/events/view/${DEMO.events.tdc}`, ADMIN)).toBe(200);
		expect(await status(`/en/admin/users/view/${DEMO.users.unvalidated}`, ADMIN)).toBe(200);
		// Unknown stays 404, other pages 200, anonymous visitors are the login redirect's business.
		expect(await status(`/en/admin/events/view/${unknown}`, OWNER)).toBe(404);
		expect(await status('/en/admin/events/list', OWNER)).toBe(200);
		expect(await status(`/en/admin/events/view/${DEMO.events.tdc}`, null)).toBe(200);
	});
});
