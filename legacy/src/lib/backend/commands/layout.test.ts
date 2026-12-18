import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
	ADMIN,
	contextFor,
	createDemoDatabase,
	DEMO,
	DRIVER_KINDS,
	LOCAL,
	OTHER,
	OWNER,
	type TestDatabase
} from '#lib/server/db/testing.ts';
import type {
	Booth,
	BoothOption,
	Floor,
	LayoutSaveResult,
	Paginated,
	Ref,
	Room,
	Venue
} from '#lib/types.ts';
import type { CommandContext } from '../context.ts';
import { executeCommand } from './index.ts';

/** Floors, rooms, booths, nested venue editing (BR-039, OQ-016), copy (BR-038), options (OQ-004). */
describe.each(DRIVER_KINDS)('venue layout commands (%s)', (kind) => {
	let db: TestDatabase;

	beforeEach(async () => {
		db = await createDemoDatabase(kind);
	});

	afterEach(() => db.close());

	const call = <T>(ctx: CommandContext, command: string, params: Record<string, unknown> = {}) =>
		executeCommand(command, params, ctx, db) as Promise<T>;
	const admin = contextFor(ADMIN);
	const owner = contextFor(OWNER); // creator of the "Custom" venue
	const other = contextFor(OTHER);
	const count = async (sql: string, params: string[] = []) =>
		Number((await db.get<{ n: number }>(sql, params))?.n);

	describe('floors (ADM-007)', () => {
		it('lists every floor to admins and the floors of owned venues to others (legacy FloorCrudControllerTest)', async () => {
			expect((await call<Paginated<Floor>>(admin, 'list_floors')).total).toBe(8);
			const own = await call<Paginated<Floor>>(owner, 'list_floors');
			expect(own.items.map((f) => f.name)).toEqual([
				'1st floor',
				'2nd floor',
				'Exterior tent',
				'Ground floor'
			]);
			expect(
				(await call<Paginated<Floor>>(admin, 'list_floors', { venueId: DEMO.venues.cpc })).total
			).toBe(4);
		});

		it('gets a floor with its rooms; forbidden for non-owners; not_found', async () => {
			const floor = await call<Floor>(admin, 'get_floor', { floorId: DEMO.floors.rdc });
			expect(floor).toMatchObject({ name: 'RDC', venue_name: 'CPC' });
			expect(floor.rooms.map((r) => r.name)).toEqual([
				'Hall jeux',
				'Hall principal',
				'Salle musique'
			]);
			await expect(call(owner, 'get_floor', { floorId: DEMO.floors.rdc })).rejects.toMatchObject({
				code: 'forbidden'
			});
			await expect(call(admin, 'get_floor', { floorId: 'nope' })).rejects.toMatchObject({
				code: 'not_found'
			});
		});

		it('creates a floor with nested rooms and booths (BR-039)', async () => {
			const floor = await call<Floor>(owner, 'create_floor', {
				payload: {
					name: ' Étage 3 ',
					venue_id: DEMO.venues.custom,
					rooms: [
						{
							name: 'Salle A',
							booths: [
								{
									name: 'Table 1',
									max_number_of_participants: 4,
									available_equipment: { chairs: 4 }
								}
							]
						}
					]
				}
			});
			expect(floor).toMatchObject({ name: 'Étage 3', rooms: [{ name: 'Salle A' }] });
			const booths = await call<Paginated<Booth>>(owner, 'list_booths', { floorId: floor.id });
			expect(booths.items[0]).toMatchObject({
				name: 'Table 1',
				max_number_of_participants: 4,
				available_equipment: { chairs: 4 },
				allow_attendee_registration: true,
				label: 'Custom - Étage 3 - Salle A - Table 1'
			});
		});

		it('validates names and the venue reference (BR-002)', async () => {
			await expect(
				call(admin, 'create_floor', { payload: { name: '', venue_id: '', rooms: [{ name: ' ' }] } })
			).rejects.toMatchObject({
				code: 'validation_failed',
				violations: [
					{ field: 'name', message: 'validators.name_blank' },
					{ field: 'venue_id', message: 'validators.required' },
					{ field: 'rooms.0.name', message: 'validators.name_blank' }
				]
			});
			await expect(
				call(admin, 'create_floor', { payload: { name: 'X', venue_id: 'missing' } })
			).rejects.toMatchObject({
				code: 'validation_failed',
				violations: [{ field: 'venue_id', message: 'validators.not_found' }]
			});
		});

		it('forbids creating a floor in a venue the user does not own (OQ-004)', async () => {
			await expect(
				call(owner, 'create_floor', { payload: { name: 'X', venue_id: DEMO.venues.cpc } })
			).rejects.toMatchObject({ code: 'forbidden' });
		});

		it('updates a floor; the venue cannot change', async () => {
			const updated = await call<Floor>(owner, 'update_floor', {
				floorId: DEMO.floors.groundFloor,
				payload: { name: 'Rez-de-chaussée', venue_id: DEMO.venues.custom }
			});
			expect(updated.name).toBe('Rez-de-chaussée');
			await expect(
				call(admin, 'update_floor', {
					floorId: DEMO.floors.rdc,
					payload: { name: 'RDC', venue_id: DEMO.venues.custom }
				})
			).rejects.toMatchObject({
				violations: [{ field: 'venue_id', message: 'validators.cannot_change' }]
			});
			await expect(
				call(other, 'update_floor', {
					floorId: DEMO.floors.groundFloor,
					payload: { name: 'X', venue_id: DEMO.venues.custom }
				})
			).rejects.toMatchObject({ code: 'forbidden' });
		});

		it('deletes an empty floor (admin only) and refuses floors with rooms (OQ-016)', async () => {
			const floor = await call<Floor>(admin, 'create_floor', {
				payload: { name: 'Empty', venue_id: DEMO.venues.cpc }
			});
			await expect(call(owner, 'delete_floor', { floorId: floor.id })).rejects.toMatchObject({
				code: 'forbidden'
			});
			await expect(call(admin, 'delete_floor', { floorId: DEMO.floors.rdc })).rejects.toMatchObject(
				{
					code: 'conflict',
					message: 'errors.delete_has_dependents'
				}
			);
			await expect(call(admin, 'delete_floor', { floorId: floor.id })).resolves.toBeNull();
		});
	});

	describe('rooms (ADM-008)', () => {
		it('lists rooms scoped to owned venues (legacy RoomCrudControllerTest: 12 / 7)', async () => {
			expect((await call<Paginated<Room>>(admin, 'list_rooms')).total).toBe(12);
			const own = await call<Paginated<Room>>(owner, 'list_rooms');
			expect(own.total).toBe(7);
			expect(own.items.every((room) => room.name.startsWith('Custom'))).toBe(true);
		});

		it('creates, updates (nested booths), deletes', async () => {
			const room = await call<Room>(admin, 'create_room', {
				payload: { name: 'Salle B', floor_id: DEMO.floors.rdc }
			});
			expect(room).toMatchObject({ floor_name: 'RDC', venue_name: 'CPC', booths: [] });
			const updated = await call<Room>(admin, 'update_room', {
				roomId: room.id,
				payload: {
					name: 'Salle B2',
					floor_id: DEMO.floors.rdc,
					booths: [{ name: 'B1', max_number_of_participants: null, available_equipment: {} }]
				}
			});
			expect(updated).toMatchObject({ name: 'Salle B2', booths: [{ name: 'B1' }] });
			await expect(call(admin, 'delete_room', { roomId: room.id })).rejects.toMatchObject({
				code: 'conflict'
			});
			await expect(
				call(admin, 'update_room', {
					roomId: room.id,
					payload: { name: 'Salle B2', floor_id: DEMO.floors.groundFloor }
				})
			).rejects.toMatchObject({
				violations: [{ field: 'floor_id', message: 'validators.cannot_change' }]
			});
		});

		it('forbids non-owners and reports unknown rooms', async () => {
			await expect(
				call(owner, 'get_room', { roomId: DEMO.rooms.hallPrincipal })
			).rejects.toMatchObject({
				code: 'forbidden'
			});
			await expect(call(admin, 'get_room', { roomId: 'x' })).rejects.toMatchObject({
				code: 'not_found'
			});
			await expect(
				call(owner, 'create_room', { payload: { name: 'X', floor_id: DEMO.floors.rdc } })
			).rejects.toMatchObject({ code: 'forbidden' });
		});
	});

	describe('booths (ADM-009)', () => {
		it('lists booths scoped to owned venues (legacy BoothCrudControllerTest: 14 / 1)', async () => {
			expect((await call<Paginated<Booth>>(admin, 'list_booths')).total).toBe(14);
			const own = await call<Paginated<Booth>>(owner, 'list_booths');
			expect(own.items.map((b) => b.name)).toEqual(['Custom Main hall table 1']);
			expect(own.items[0].allow_attendee_registration).toBe(false);
		});

		it('creates and updates a booth with equipment (BR-037)', async () => {
			const booth = await call<Booth>(admin, 'create_booth', {
				payload: {
					name: 'Hall jeux 06',
					room_id: DEMO.rooms.hallJeux,
					max_number_of_participants: 6,
					available_equipment: { ' table ': 1 },
					allow_attendee_registration: false
				}
			});
			expect(booth).toMatchObject({
				available_equipment: { table: 1 },
				allow_attendee_registration: false,
				label: 'CPC - RDC - Hall jeux - Hall jeux 06'
			});
			const moved = await call<Booth>(admin, 'update_booth', {
				boothId: booth.id,
				payload: { ...booth, room_id: DEMO.rooms.scene, available_equipment: {} }
			});
			expect(moved).toMatchObject({ room_name: 'Scène', floor_name: 'Entresol' });
		});

		it('validates participants and equipment', async () => {
			await expect(
				call(admin, 'create_booth', {
					payload: {
						name: 'X',
						room_id: DEMO.rooms.hallJeux,
						max_number_of_participants: -1,
						available_equipment: { chairs: -2 }
					}
				})
			).rejects.toMatchObject({
				violations: [
					{ field: 'max_number_of_participants', message: 'validators.integer_invalid' },
					{ field: 'available_equipment', message: 'validators.equipment_invalid' }
				]
			});
			await expect(
				call(admin, 'create_booth', {
					payload: { name: 'X', room_id: DEMO.rooms.hallJeux, max_number_of_participants: 'many' }
				})
			).rejects.toMatchObject({ code: 'invalid_params' });
		});

		it('refuses to move a booth to a room of a venue the user cannot edit', async () => {
			await expect(
				call(owner, 'update_booth', {
					boothId: DEMO.booths.customTable,
					payload: {
						name: 'X',
						room_id: DEMO.rooms.scene,
						max_number_of_participants: null,
						available_equipment: {}
					}
				})
			).rejects.toMatchObject({ code: 'forbidden' });
		});

		it('deletes an unused booth, refuses one used by time slots (OQ-016)', async () => {
			await expect(
				call(admin, 'delete_booth', { boothId: DEMO.booths.jdr1 })
			).rejects.toMatchObject({
				code: 'conflict'
			});
			await expect(call(admin, 'delete_booth', { boothId: DEMO.booths.jdr2 })).resolves.toBeNull();
			await expect(
				call(other, 'delete_booth', { boothId: DEMO.booths.jdr2 })
			).rejects.toMatchObject({
				code: 'forbidden'
			});
		});
	});

	describe('nested venue editing (ADM-004, BR-039, OQ-016)', () => {
		it('creates a venue with its whole layout', async () => {
			const venue = await call<Venue>(owner, 'create_venue', {
				payload: {
					name: 'Nested',
					floors: [
						{
							name: 'F1',
							rooms: [
								{
									name: 'R1',
									booths: [{ name: 'B1', max_number_of_participants: 2, available_equipment: {} }]
								}
							]
						},
						{ name: 'F2' }
					]
				}
			});
			expect(venue.floors.map((f) => f.name)).toEqual(['F1', 'F2']);
			expect(venue.creator_ids).toEqual([OWNER.id]);
			expect(venue.creators).toEqual([{ id: OWNER.id, name: 'visitor (visitor@test.localhost)' }]);
			expect(await count('SELECT COUNT(*) AS n FROM booths WHERE name = ?', ['B1'])).toBe(1);
		});

		it('updates, creates and really deletes nested items in one update', async () => {
			const venue = await call<Venue>(owner, 'get_venue', { venueId: DEMO.venues.custom });
			const ground = venue.floors.find((f) => f.name === 'Ground floor')!;
			await call<Venue>(owner, 'update_venue', {
				venueId: venue.id,
				payload: {
					name: 'Custom',
					floors: [
						{
							id: ground.id,
							name: 'Ground',
							rooms: [{ id: DEMO.rooms.customEntryHall, name: 'Entry' }, { name: 'New room' }]
						},
						{ name: 'Roof' }
					]
				}
			});
			const updated = await call<Venue>(owner, 'get_venue', { venueId: venue.id });
			expect(updated.floors.map((f) => f.name)).toEqual(['Ground', 'Roof']);
			const floor = await call<Floor>(owner, 'get_floor', { floorId: ground.id });
			expect(floor.rooms.map((r) => r.name)).toEqual(['Entry', 'New room']);
			// `booths` omitted: the booth of the entry hall is kept.
			expect(
				await count('SELECT COUNT(*) AS n FROM booths WHERE room_id = ?', [
					DEMO.rooms.customEntryHall
				])
			).toBe(1);
			// Removed floors (Exterior tent...) were deleted with their rooms.
			expect(await count("SELECT COUNT(*) AS n FROM rooms WHERE name = 'Custom Tent'")).toBe(0);
		});

		it('keeps removed items used by time slots and saves the rest (OQ-016, QUIRKS-1 Q-13)', async () => {
			const saved = await call<LayoutSaveResult<Venue>>(admin, 'update_venue', {
				venueId: DEMO.venues.cpc,
				payload: { name: 'CPC renamed', floors: [] }
			});
			expect(saved.name).toBe('CPC renamed');
			expect(saved.floors.map((f) => f.name)).toEqual(['Entresol', 'RDC']);
			expect(saved.kept).toEqual([
				{
					kind: 'floor',
					id: DEMO.floors.rdc,
					name: 'RDC',
					label: 'CPC renamed - RDC',
					reason: 'used_by_time_slots',
					time_slots_count: 8
				},
				{
					kind: 'floor',
					id: '1625a324-e9ad-4227-8615-b07450dce2fd',
					name: 'Entresol',
					label: 'CPC renamed - Entresol',
					reason: 'used_by_time_slots',
					time_slots_count: 3
				}
			]);
			// A kept floor keeps its whole subtree, used or not.
			const rooms = await db.query('SELECT id FROM rooms WHERE floor_id = ?', [DEMO.floors.rdc]);
			expect(rooms).toHaveLength(3);
		});

		it('keeps a used booth inside a kept room, deletes unused siblings (Q-13)', async () => {
			const saved = await call<LayoutSaveResult<Venue>>(admin, 'update_venue', {
				venueId: DEMO.venues.cpc,
				payload: {
					name: 'CPC',
					floors: [
						{
							id: DEMO.floors.rdc,
							name: 'RDC',
							rooms: [{ id: DEMO.rooms.hallPrincipal, name: 'Hall principal', booths: [] }]
						},
						{ id: '1625a324-e9ad-4227-8615-b07450dce2fd', name: 'Entresol' }
					]
				}
			});
			expect(saved.kept.map((k) => [k.kind, k.name, k.time_slots_count])).toEqual([
				['room', 'Hall jeux', 4],
				['booth', 'Table face pôle JdR 1', 4]
			]);
			expect(
				await db.get('SELECT id FROM booths WHERE id = ?', [DEMO.booths.jdr2])
			).toBeUndefined();
			expect(
				await db.get("SELECT id FROM rooms WHERE name = 'Salle musique' AND floor_id = ?", [
					DEMO.floors.rdc
				])
			).toBeUndefined();
			const floors = await db.query('SELECT name FROM floors WHERE venue_id = ? ORDER BY name', [
				DEMO.venues.cpc
			]);
			expect(floors).toEqual([{ name: 'Entresol' }, { name: 'RDC' }]);
		});

		it('reports nested ids that do not belong to the parent', async () => {
			await expect(
				call(owner, 'update_venue', {
					venueId: DEMO.venues.custom,
					payload: { name: 'Custom', floors: [{ id: DEMO.floors.rdc, name: 'Stolen' }] }
				})
			).rejects.toMatchObject({
				violations: [{ field: 'floors.0.id', message: 'validators.not_found' }]
			});
		});

		it('keeps a non-admin author among the creators (OQ-003, OQ-007)', async () => {
			const venue = await call<Venue>(owner, 'update_venue', {
				venueId: DEMO.venues.custom,
				payload: { name: 'Custom', creator_ids: [OTHER.id] }
			});
			expect(venue.creator_ids.sort()).toEqual([OTHER.id, OWNER.id].sort());
			await expect(
				call(owner, 'update_venue', {
					venueId: DEMO.venues.custom,
					payload: { name: 'Custom', creator_ids: ['ghost'] }
				})
			).rejects.toMatchObject({
				violations: [{ field: 'creator_ids', message: 'validators.user_not_found' }]
			});
		});
	});

	describe('copy_venue (BR-038, ADM-005)', () => {
		it('deep-copies the venue with new ids, creators and booth fields, without events', async () => {
			const copy = await call<Venue>(owner, 'copy_venue', {
				venueId: DEMO.venues.custom,
				name: 'Custom - Copie'
			});
			expect(copy.id).not.toBe(DEMO.venues.custom);
			expect(copy).toMatchObject({
				name: 'Custom - Copie',
				city: 'Paris',
				creator_ids: [OWNER.id]
			});
			expect(copy.created_at).toBe('2026-01-15T10:30:00');
			expect(copy.floors.map((f) => f.name).sort()).toEqual(
				['1st floor', '2nd floor', 'Exterior tent', 'Ground floor'].sort()
			);
			expect(copy.floors.some((f) => f.id === DEMO.floors.groundFloor)).toBe(false);
			const booths = await call<Paginated<Booth>>(owner, 'list_booths', { venueId: copy.id });
			expect(booths.items).toMatchObject([
				{
					name: 'Custom Main hall table 1',
					max_number_of_participants: 6,
					allow_attendee_registration: false
				}
			]);
			expect(await count('SELECT COUNT(*) AS n FROM events WHERE venue_id = ?', [copy.id])).toBe(0);
		});

		it('validates the name, forbids non-owners, reports unknown venues', async () => {
			await expect(
				call(owner, 'copy_venue', { venueId: DEMO.venues.custom, name: ' ' })
			).rejects.toMatchObject({
				violations: [{ field: 'name', message: 'validators.name_blank' }]
			});
			await expect(
				call(owner, 'copy_venue', { venueId: DEMO.venues.cpc, name: 'X' })
			).rejects.toMatchObject({
				code: 'forbidden'
			});
			await expect(call(admin, 'copy_venue', { venueId: 'x', name: 'X' })).rejects.toMatchObject({
				code: 'not_found'
			});
			await expect(
				call(LOCAL, 'copy_venue', { venueId: DEMO.venues.cpc, name: 'CPC 2' })
			).resolves.toMatchObject({
				name: 'CPC 2'
			});
		});
	});

	describe('options (OQ-004)', () => {
		it('filters venue/floor/room/booth options by ownership', async () => {
			expect((await call<Ref[]>(owner, 'list_venue_options')).map((v) => v.name)).toEqual([
				'Custom'
			]);
			expect((await call<Ref[]>(admin, 'list_venue_options')).map((v) => v.name)).toEqual([
				'CPC',
				'Custom'
			]);
			expect(await call<Ref[]>(owner, 'list_floor_options', { venueId: DEMO.venues.cpc })).toEqual(
				[]
			);
			expect((await call<Ref[]>(owner, 'list_room_options')).length).toBe(7);
			const booths = await call<BoothOption[]>(owner, 'list_booth_options');
			expect(booths).toEqual([
				{
					id: DEMO.booths.customTable,
					name: 'Custom Main hall table 1',
					label: 'Custom - Ground floor - Custom Entry hall - Custom Main hall table 1',
					venue_id: DEMO.venues.custom
				}
			]);
		});

		it('lists the booths of an event venue to its creators', async () => {
			expect(
				(await call<BoothOption[]>(other, 'list_event_booth_options', { eventId: DEMO.events.tdc }))
					.length
			).toBe(13);
			expect(await call(owner, 'list_event_booth_options', { eventId: DEMO.events.tdc })).toEqual(
				[]
			);
		});

		it('searches users: exact match for non-admins, LIKE for admins (D-3 OQ-004)', async () => {
			expect(await call<Ref[]>(owner, 'list_user_options', { search: 'ash' })).toEqual([
				{ id: OTHER.id, name: 'ash (ash@test.localhost)' }
			]);
			expect(await call<Ref[]>(owner, 'list_user_options', { search: 'as' })).toEqual([]);
			expect(
				await call<Ref[]>(owner, 'list_user_options', { search: 'ASH@test.localhost' })
			).toHaveLength(1);
			expect(await call<Ref[]>(owner, 'list_user_options')).toEqual([]);
			expect(
				(await call<Ref[]>(admin, 'list_user_options', { search: 'test.localhost' })).length
			).toBe(4);
		});
	});
});
