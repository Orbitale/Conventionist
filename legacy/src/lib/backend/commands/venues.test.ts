import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
	ADMIN,
	contextFor,
	createTestDatabase,
	DRIVER_KINDS,
	insertUsers,
	LOCAL,
	OTHER,
	OWNER,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import type { Paginated, Venue, VenueListItem } from '#lib/types.ts';
import type { CommandContext } from '../context.ts';
import { executeCommand } from './index.ts';

// 1x1 transparent PNG.
const PNG =
	'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

function payload(overrides: Record<string, unknown> = {}) {
	return {
		name: 'CPC',
		address1: '12 rue des Jeux',
		address2: null,
		state: null,
		zip_code: '43000',
		city: 'Le Puy',
		country: 'FR',
		latitude: null,
		longitude: null,
		contact_name: null,
		contact_email: null,
		contact_phone: null,
		...overrides
	};
}

/** The same scenarios run on both TS drivers: the demo and the web targets must agree. */
describe.each(DRIVER_KINDS)('venue commands (%s)', (kind) => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createTestDatabase(kind);
		await insertUsers(db);
	});

	afterEach(() => db.close());

	const call = <T>(ctx: CommandContext, command: string, params: Record<string, unknown> = {}) =>
		executeCommand(command, params, ctx, db) as Promise<T>;

	const create = (ctx: CommandContext, overrides: Record<string, unknown> = {}) =>
		call<Venue>(ctx, 'create_venue', { payload: payload(overrides) });

	describe('create_venue', () => {
		it('creates a venue with trimmed fields and blank values as null', async () => {
			const venue = await create(contextFor(ADMIN), {
				name: '  CPC  ',
				address2: '   ',
				contact_email: 'contact@example.com'
			});
			expect(venue).toMatchObject({
				name: 'CPC',
				address1: '12 rue des Jeux',
				address2: null,
				city: 'Le Puy',
				contact_email: 'contact@example.com',
				map_image: null,
				floors: [],
				created_at: '2026-01-15T10:30:00',
				updated_at: '2026-01-15T10:30:00'
			});
			expect(venue.id).toMatch(/^[0-9a-f-]{36}$/);
		});

		it('makes a non-admin creator the owner, but not an admin', async () => {
			expect((await create(contextFor(OWNER))).creator_ids).toEqual([OWNER.id]);
			expect((await create(contextFor(ADMIN))).creator_ids).toEqual([]);
		});

		it('rejects a blank name and an invalid e-mail with violations', async () => {
			await expect(
				create(contextFor(ADMIN), { name: ' ', contact_email: 'nope' })
			).rejects.toMatchObject({
				code: 'validation_failed',
				violations: [
					{ field: 'name', message: 'validators.name_blank' },
					{ field: 'contact_email', message: 'validators.email_invalid' }
				]
			});
		});

		it('rejects too long values', async () => {
			await expect(create(contextFor(ADMIN), { city: 'x'.repeat(256) })).rejects.toMatchObject({
				code: 'validation_failed',
				violations: [{ field: 'city', message: 'validators.too_long', params: { max: 255 } }]
			});
		});

		it('stores a map image with its mime type and dimensions', async () => {
			const venue = await create(contextFor(ADMIN), {
				map_image: PNG,
				map_width: 1,
				map_height: 1
			});
			expect(venue).toMatchObject({
				map_image: PNG,
				map_width: 1,
				map_height: 1,
				map_mime_type: 'image/png'
			});
		});

		it('rejects invalid map images', async () => {
			for (const [image, message] of [
				['data:image/svg+xml;base64,PHN2Zz4=', 'validators.image_invalid'],
				['https://example.com/map.png', 'validators.image_invalid'],
				// F-29: the bytes must match the declared type.
				['data:image/png;base64,R0lGODlhAQABAAAAACw=', 'validators.image_invalid'],
				['data:image/jpeg;base64,iVBORw0KGgo=', 'validators.image_invalid'],
				// Signature only: no readable dimensions, and none from the client.
				['data:image/png;base64,iVBORw0KGgo=', 'validators.map_dimensions_invalid']
			]) {
				await expect(
					create(contextFor(ADMIN), { map_image: image, map_width: null, map_height: null })
				).rejects.toMatchObject({
					code: 'validation_failed',
					violations: [{ field: 'map_image', message }]
				});
			}
		});

		it('rejects malformed parameters', async () => {
			await expect(call(contextFor(ADMIN), 'create_venue', {})).rejects.toMatchObject({
				code: 'invalid_params'
			});
			await expect(
				call(contextFor(ADMIN), 'create_venue', { payload: payload({ name: 42 }) })
			).rejects.toMatchObject({ code: 'invalid_params' });
		});

		it('requires an authenticated user', async () => {
			await expect(create(contextFor(null))).rejects.toMatchObject({ code: 'unauthenticated' });
		});
	});

	describe('get_venue', () => {
		it('returns the venue with its floors to its creators and to admins', async () => {
			const venue = await create(contextFor(OWNER));
			await db.run(
				"INSERT INTO floors (id, name, venue_id) VALUES ('f2', 'Étage 1', ?), ('f1', 'RDC', ?)",
				[venue.id, venue.id]
			);
			for (const user of [OWNER, ADMIN]) {
				const found = await call<Venue>(contextFor(user), 'get_venue', { venueId: venue.id });
				expect(found.floors).toEqual([
					{ id: 'f1', name: 'RDC' },
					{ id: 'f2', name: 'Étage 1' }
				]);
			}
		});

		it('forbids other users', async () => {
			const venue = await create(contextFor(OWNER));
			await expect(
				call(contextFor(OTHER), 'get_venue', { venueId: venue.id })
			).rejects.toMatchObject({
				code: 'forbidden'
			});
		});

		it('reports unknown venues', async () => {
			await expect(
				call(contextFor(ADMIN), 'get_venue', { venueId: 'missing' })
			).rejects.toMatchObject({
				code: 'not_found'
			});
		});
	});

	describe('list_venues', () => {
		beforeEach(async () => {
			let minute = 0;
			for (const [user, name, city] of [
				[OWNER, 'Bravo', 'Paris'],
				[OWNER, 'alpha', 'Lyon'],
				[OTHER, 'Charlie', 'Paris'],
				[ADMIN, 'Delta_100%', 'Nantes']
			] as const) {
				const ctx = { ...contextFor(user), now: () => new Date(2026, 0, 1, 0, minute++) };
				await create(ctx, { name, city });
			}
		});

		const names = (result: Paginated<VenueListItem>) => result.items.map((item) => item.name);

		it('lists every venue to admins, newest first by default', async () => {
			const result = await call<Paginated<VenueListItem>>(contextFor(ADMIN), 'list_venues');
			expect(names(result)).toEqual(['Delta_100%', 'Charlie', 'alpha', 'Bravo']);
			expect(result).toMatchObject({ total: 4, page: 1, per_page: 20 });
			expect(result.items[0]).toMatchObject({ has_map: false, floors_count: 0 });
			expect(result.items[0]).not.toHaveProperty('map_image');
		});

		it('only lists the venues a non-admin created', async () => {
			const result = await call<Paginated<VenueListItem>>(contextFor(OWNER), 'list_venues');
			expect(names(result)).toEqual(['alpha', 'Bravo']);
			expect(result.total).toBe(2);
		});

		it('sorts case-insensitively by a whitelisted column', async () => {
			const result = await call<Paginated<VenueListItem>>(contextFor(ADMIN), 'list_venues', {
				sort: 'name',
				direction: 'asc'
			});
			expect(names(result)).toEqual(['alpha', 'Bravo', 'Charlie', 'Delta_100%']);
			await expect(
				call(contextFor(ADMIN), 'list_venues', { sort: 'name; DROP TABLE venues' })
			).rejects.toMatchObject({ code: 'invalid_params' });
		});

		it('paginates', async () => {
			const result = await call<Paginated<VenueListItem>>(contextFor(ADMIN), 'list_venues', {
				sort: 'name',
				direction: 'asc',
				page: 2,
				perPage: 3
			});
			expect(names(result)).toEqual(['Delta_100%']);
			expect(result).toMatchObject({ total: 4, page: 2, per_page: 3 });
		});

		it('searches by name and city, with LIKE wildcards escaped', async () => {
			const search = (term: string) =>
				call<Paginated<VenueListItem>>(contextFor(ADMIN), 'list_venues', { search: term }).then(
					names
				);
			expect(await search('paris')).toEqual(['Charlie', 'Bravo']);
			expect(await search('_100%')).toEqual(['Delta_100%']);
			expect(await search('%')).toEqual(['Delta_100%']);
		});
	});

	describe('update_venue', () => {
		it('updates the fields and the update date of an owned venue', async () => {
			const venue = await create(contextFor(OWNER), {
				map_image: PNG,
				map_width: 1,
				map_height: 1
			});
			const ctx = { ...contextFor(OWNER), now: () => new Date(2026, 1, 1, 12, 0, 0) };
			const updated = await call<Venue>(ctx, 'update_venue', {
				venueId: venue.id,
				payload: payload({ name: 'CPC 2', city: null })
			});
			expect(updated).toMatchObject({
				name: 'CPC 2',
				city: null,
				created_at: '2026-01-15T10:30:00',
				updated_at: '2026-02-01T12:00:00',
				// `map_image` absent from the payload: the map is kept.
				map_image: PNG
			});
		});

		it('removes the map with map_image: null', async () => {
			const venue = await create(contextFor(ADMIN), {
				map_image: PNG,
				map_width: 1,
				map_height: 1
			});
			const updated = await call<Venue>(contextFor(ADMIN), 'update_venue', {
				venueId: venue.id,
				payload: payload({ map_image: null })
			});
			expect(updated).toMatchObject({
				map_image: null,
				map_width: null,
				map_height: null,
				map_mime_type: null
			});
		});

		it('forbids other users and validates the payload', async () => {
			const venue = await create(contextFor(OWNER));
			await expect(
				call(contextFor(OTHER), 'update_venue', { venueId: venue.id, payload: payload() })
			).rejects.toMatchObject({ code: 'forbidden' });
			await expect(
				call(contextFor(OWNER), 'update_venue', {
					venueId: venue.id,
					payload: payload({ name: '' })
				})
			).rejects.toMatchObject({ code: 'validation_failed' });
		});
	});

	describe('delete_venue', () => {
		it('lets admins delete a venue and its creator links', async () => {
			const venue = await create(contextFor(OWNER));
			await expect(
				call(contextFor(ADMIN), 'delete_venue', { venueId: venue.id })
			).resolves.toBeNull();
			await expect(
				call(contextFor(ADMIN), 'get_venue', { venueId: venue.id })
			).rejects.toMatchObject({
				code: 'not_found'
			});
			expect(await db.query('SELECT * FROM venue_creators')).toEqual([]);
		});

		it('is admin-only, even for the creators (VenueVoter::CAN_DELETE_VENUE)', async () => {
			const venue = await create(contextFor(OWNER));
			await expect(
				call(contextFor(OWNER), 'delete_venue', { venueId: venue.id })
			).rejects.toMatchObject({
				code: 'forbidden'
			});
		});

		it('refuses to delete a venue that still has floors', async () => {
			const venue = await create(contextFor(ADMIN));
			await db.run("INSERT INTO floors (id, name, venue_id) VALUES ('f1', 'RDC', ?)", [venue.id]);
			await expect(
				call(contextFor(ADMIN), 'delete_venue', { venueId: venue.id })
			).rejects.toMatchObject({
				code: 'conflict',
				message: 'errors.delete_has_dependents'
			});
		});
	});

	it('runs every command as the local administrator in local modes', async () => {
		const venue = await create(LOCAL);
		expect(venue.creator_ids).toEqual([]);
		await expect(call(LOCAL, 'delete_venue', { venueId: venue.id })).resolves.toBeNull();
	});
});
