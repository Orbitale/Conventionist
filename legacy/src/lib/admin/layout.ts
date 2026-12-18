import type {
	Booth,
	Equipment,
	Floor,
	NestedBoothPayload,
	NestedFloorPayload,
	NestedRoomPayload,
	Room
} from '#lib/types.ts';
import { listAll } from './options.ts';

/**
 * Editable tree of a venue layout (venue → floors → rooms → booths), for the nested forms of
 * ADM-004, ADM-007 and ADM-008 (`VenuePayload.floors`, `FloorPayload.rooms`, `RoomPayload.booths`).
 * `key` is a client-side identity for keyed `#each` blocks.
 */
export interface BoothNode {
	key: number;
	id: string | null;
	name: string;
	max_number_of_participants: number | null;
	available_equipment: Equipment;
	allow_attendee_registration: boolean;
}

export interface RoomNode {
	key: number;
	id: string | null;
	name: string;
	booths: BoothNode[];
}

export interface FloorNode {
	key: number;
	id: string | null;
	name: string;
	rooms: RoomNode[];
}

let nextKey = 1;
export function newKey(): number {
	return nextKey++;
}

export function newBooth(): BoothNode {
	return {
		key: newKey(),
		id: null,
		name: '',
		max_number_of_participants: null,
		available_equipment: {},
		allow_attendee_registration: true
	};
}

export function newRoom(): RoomNode {
	return { key: newKey(), id: null, name: '', booths: [] };
}

export function newFloor(): FloorNode {
	return { key: newKey(), id: null, name: '', rooms: [] };
}

const byName = (a: { name: string }, b: { name: string }) =>
	a.name.localeCompare(b.name, undefined, { sensitivity: 'base' });

function boothNode(booth: Booth): BoothNode {
	return {
		key: newKey(),
		id: booth.id,
		name: booth.name,
		max_number_of_participants: booth.max_number_of_participants,
		available_equipment: { ...booth.available_equipment },
		allow_attendee_registration: booth.allow_attendee_registration
	};
}

export function buildRooms(rooms: Room[], booths: Booth[]): RoomNode[] {
	return [...rooms].sort(byName).map((room) => ({
		key: newKey(),
		id: room.id,
		name: room.name,
		booths: booths
			.filter((booth) => booth.room_id === room.id)
			.sort(byName)
			.map(boothNode)
	}));
}

export function buildFloors(floors: Floor[], rooms: Room[], booths: Booth[]): FloorNode[] {
	return [...floors].sort(byName).map((floor) => ({
		key: newKey(),
		id: floor.id,
		name: floor.name,
		rooms: buildRooms(
			rooms.filter((room) => room.floor_id === floor.id),
			booths
		)
	}));
}

export async function loadVenueLayout(venueId: string): Promise<FloorNode[]> {
	const [floors, rooms, booths] = await Promise.all([
		listAll<Floor>('list_floors', { venueId }),
		listAll<Room>('list_rooms', { venueId }),
		listAll<Booth>('list_booths', { venueId })
	]);
	return buildFloors(floors, rooms, booths);
}

export async function loadFloorLayout(floorId: string): Promise<RoomNode[]> {
	const [rooms, booths] = await Promise.all([
		listAll<Room>('list_rooms', { floorId }),
		listAll<Booth>('list_booths', { floorId })
	]);
	return buildRooms(rooms, booths);
}

export async function loadRoomLayout(roomId: string): Promise<BoothNode[]> {
	const booths = await listAll<Booth>('list_booths', { roomId });
	return [...booths].sort(byName).map(boothNode);
}

export function boothsPayload(booths: BoothNode[]): NestedBoothPayload[] {
	return booths.map((booth) => ({
		id: booth.id,
		name: booth.name,
		max_number_of_participants: booth.max_number_of_participants,
		available_equipment: booth.available_equipment,
		allow_attendee_registration: booth.allow_attendee_registration
	}));
}

export function roomsPayload(rooms: RoomNode[]): NestedRoomPayload[] {
	return rooms.map((room) => ({
		id: room.id,
		name: room.name,
		booths: boothsPayload(room.booths)
	}));
}

export function floorsPayload(floors: FloorNode[]): NestedFloorPayload[] {
	return floors.map((floor) => ({
		id: floor.id,
		name: floor.name,
		rooms: roomsPayload(floor.rooms)
	}));
}

/**
 * Layout nodes from their payload (`floorsPayload`…, e.g. values carried over a language switch,
 * SA-01): every node gets its client-side `key` back. Nodes that have one keep it.
 */
export function withKeys(nodes: unknown[]): unknown[] {
	return nodes.map((node) => {
		if (!node || typeof node !== 'object') {
			return node;
		}
		const copy: Record<string, unknown> = { ...(node as Record<string, unknown>) };
		copy.key ??= newKey();
		for (const children of ['rooms', 'booths']) {
			if (Array.isArray(copy[children])) {
				copy[children] = withKeys(copy[children] as unknown[]);
			}
		}
		return copy;
	});
}
