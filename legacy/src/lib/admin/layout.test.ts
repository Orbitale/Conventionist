import { describe, expect, it } from 'vitest';
import type { Booth, Floor, Room } from '#lib/types.ts';
import { buildFloors, floorsPayload, newBooth, newFloor } from './layout.ts';

const floor = (id: string, name: string): Floor => ({
	id,
	name,
	venue_id: 'v',
	venue_name: 'V',
	rooms: []
});
const room = (id: string, name: string, floor_id: string): Room => ({
	id,
	name,
	floor_id,
	floor_name: '',
	venue_id: 'v',
	venue_name: 'V',
	booths: []
});
const booth = (id: string, name: string, room_id: string): Booth => ({
	id,
	name,
	room_id,
	max_number_of_participants: 5,
	available_equipment: { table: 2 },
	allow_attendee_registration: true,
	room_name: '',
	floor_id: '',
	floor_name: '',
	venue_id: 'v',
	venue_name: 'V',
	label: ''
});

describe('venue layout tree', () => {
	it('nests floors, rooms and booths sorted by name, and serialises them', () => {
		const tree = buildFloors(
			[floor('f2', 'Étage 2'), floor('f1', 'Entresol')],
			[room('r1', 'Scène', 'f1'), room('r2', 'Hall', 'f2')],
			[booth('b1', 'Public', 'r1'), booth('b2', 'Autre', 'r1')]
		);
		expect(tree.map((f) => f.name)).toEqual(['Entresol', 'Étage 2']);
		expect(tree[0].rooms[0].booths.map((b) => b.name)).toEqual(['Autre', 'Public']);

		tree[1].rooms[0].booths.push({ ...newBooth(), name: 'New' });
		tree.push({ ...newFloor(), name: 'Roof' });
		const payload = floorsPayload(tree);
		expect(payload[0]).toEqual({
			id: 'f1',
			name: 'Entresol',
			rooms: [
				{
					id: 'r1',
					name: 'Scène',
					booths: [
						{
							id: 'b2',
							name: 'Autre',
							max_number_of_participants: 5,
							available_equipment: { table: 2 },
							allow_attendee_registration: true
						},
						expect.objectContaining({ id: 'b1' })
					]
				}
			]
		});
		expect(payload[1].rooms?.[0].booths?.[0]).toMatchObject({ id: null, name: 'New' });
		expect(payload[2]).toEqual({ id: null, name: 'Roof', rooms: [] });
	});
});
