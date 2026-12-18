import {
	CheckboxField,
	ChoiceField,
	CrudDefinition,
	Edit,
	List,
	New,
	NumberField,
	TextField,
	UrlAction
} from '@orbitale/svelte-admin';
import { api_call } from '#lib/api.ts';
import type {
	Booth,
	BoothPayload,
	Floor,
	FloorPayload,
	LayoutSaveResult,
	NestedBoothPayload,
	NestedRoomPayload,
	Paginated,
	Ref,
	Room,
	RoomPayload
} from '#lib/types.ts';
import { createProcessor, createProvider, listFilter, type CrudBackend } from '../crud-api.ts';
import {
	BoolBadgeField,
	ChoiceFilter,
	DynamicField,
	LayoutField,
	LinkField,
	RefListField
} from '../fields.ts';
import { loadFloorLayout, loadRoomLayout, type BoothNode, type RoomNode } from '../layout.ts';
import { adminItemUrl, type AdminCrud } from '../paths.ts';
import {
	batchDeleteAction,
	deleteAction,
	EquipmentField,
	newAction,
	num,
	flashKept,
	redirectToView,
	formOptions,
	refChoices,
	rowActions,
	str,
	withCurrentChoice,
	type CrudContext
} from './common.ts';
import { editViewAction, tokenUrl, viewOperation } from './view-actions.ts';

/**
 * Floors (ADM-007), rooms (ADM-008) and booths (ADM-009): the three levels below a venue. Floors
 * and rooms edit their children in place (nested layout field, BR-039); the parent select is
 * disabled on edit (legacy).
 */

function listOptions<T extends { id: string; name: string }>(
	ctx: CrudContext,
	crud: AdminCrud,
	entity: 'floor' | 'room' | 'booth',
	extra: Record<string, unknown> = {}
) {
	return {
		// The list heading is the section name, as in the earlier admin.
		title: `admin.${entity}.list_title`,
		search: { placeholder: 'crud.search_placeholder' },
		emptyMessage: 'crud.no_results',
		pagination: { enabled: true, itemsPerPage: 20 },
		globalActions: [newAction(ctx, crud)],
		batchActions: ctx.isAdmin ? [batchDeleteAction<T>(entity, (item) => item.name)] : [],
		rowLink: new UrlAction('common.view', adminItemUrl(ctx.locale, crud, 'view')),
		itemLabel: (item: unknown) => (item as T).name,
		...extra
	};
}

/** A parent select (venue of a floor…), preset by `?<param>=` on creation, disabled on edit. */
function parentField(
	name: string,
	label: string,
	nameKey: string,
	load: () => Promise<Ref[]>
): DynamicField {
	return new DynamicField(
		new ChoiceField(name, label, { choices: [], required: true, placeholder: '' }),
		(data) => ({
			choices: withCurrentChoice(
				async () => refChoices(await load()),
				str(data, name),
				str(data, nameKey)
			),
			disabled: typeof data.id === 'string' && data.id !== ''
		})
	);
}

// ---------------------------------------------------------------------------------------------
// Floors

type FloorWithLayout = Omit<Floor, 'rooms'> & { rooms: RoomNode[] };

export function floorPayload(data: Record<string, unknown>, current: Floor | null): FloorPayload {
	const payload: FloorPayload = {
		name: str(data, 'name'),
		venue_id: current?.venue_id ?? str(data, 'venue_id')
	};
	if (Array.isArray(data.rooms)) {
		payload.rooms = data.rooms as NestedRoomPayload[];
	}
	return payload;
}

export function floorsCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<Floor | FloorWithLayout> = {
		list: (query, rp) => {
			const venueId = listFilter(rp, 'venue');
			return api_call<Paginated<Floor>>('list_floors', {
				...query,
				...(venueId ? { venueId } : {})
			});
		},
		get: async (floorId) => {
			const [floor, rooms] = await Promise.all([
				api_call<Floor>('get_floor', { floorId }),
				loadFloorLayout(floorId)
			]);
			return { ...floor, rooms };
		},
		defaults: (rp) => ({ venue_id: str(rp, 'venue') }),
		create: async (data) => {
			const saved = await api_call<LayoutSaveResult<Floor>>('create_floor', {
				payload: floorPayload(data, null)
			});
			flashKept(saved);
			return saved;
		},
		update: async (floorId, data) => {
			const current = await api_call<Floor>('get_floor', { floorId });
			const saved = await api_call<LayoutSaveResult<Floor>>('update_floor', {
				floorId,
				payload: floorPayload(data, current)
			});
			flashKept(saved);
			return saved;
		},
		remove: (floorId) => api_call('delete_floor', { floorId })
	};
	const formFields = [
		new TextField('name', 'labels.floor_name', { required: true }),
		parentField('venue_id', 'labels.venue', 'venue_name', () =>
			api_call<Ref[]>('list_venue_options')
		),
		new LayoutField('rooms', 'labels.rooms', { help: 'admin.layout.help' })
	];
	return new CrudDefinition<unknown>({
		name: 'floors',
		label: { singular: 'labels.floor', plural: 'admin.floor.list_title' },
		operations: [
			new List(
				[
					new TextField('name', 'labels.name', { sortable: true }),
					new LinkField('venue_name', 'labels.venue', {
						crud: 'venues',
						idKey: 'venue_id',
						sortable: true
					}),
					new RefListField('rooms', 'labels.rooms', { crud: 'rooms', hideBelow: 'md' })
				],
				rowActions(ctx, 'floors', {
					remove: ctx.isAdmin
						? deleteAction<Floor>(
								(f) => f.name,
								(f) => api_call('delete_floor', { floorId: f.id })
							)
						: null
				}),
				listOptions<Floor>(ctx, 'floors', 'floor', {
					filters: [
						new ChoiceFilter('venue', 'labels.venue', {
							placeholder: 'admin.filters.all_venues',
							choices: async () => refChoices(await api_call<Ref[]>('list_venue_options'))
						})
					]
				})
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'floors'),
				...formOptions('floor', true, (saved: Floor) => saved.name)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'floors'),
				...formOptions('floor', false, (saved: Floor) => saved.name)
			}),
			viewOperation<FloorWithLayout>(
				[
					new TextField('name', 'labels.name'),
					new LinkField('venue_name', 'labels.venue', { crud: 'venues', idKey: 'venue_id' }),
					new LayoutField('rooms', 'labels.rooms')
				],
				[
					new UrlAction('labels.room', tokenUrl(ctx, 'rooms', 'new', 'floor'), 'fas fa-plus', {
						buttonKind: 'outline-secondary'
					}),
					editViewAction(ctx, 'floors')
				]
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}

// ---------------------------------------------------------------------------------------------
// Rooms

type RoomWithLayout = Omit<Room, 'booths'> & { booths: BoothNode[] };

export function roomPayload(data: Record<string, unknown>, current: Room | null): RoomPayload {
	const payload: RoomPayload = {
		name: str(data, 'name'),
		floor_id: current?.floor_id ?? str(data, 'floor_id')
	};
	if (Array.isArray(data.booths)) {
		payload.booths = data.booths as NestedBoothPayload[];
	}
	return payload;
}

export function roomsCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<Room | RoomWithLayout> = {
		list: (query) => api_call<Paginated<Room>>('list_rooms', { ...query }),
		get: async (roomId) => {
			const [room, booths] = await Promise.all([
				api_call<Room>('get_room', { roomId }),
				loadRoomLayout(roomId)
			]);
			return { ...room, booths };
		},
		defaults: (rp) => ({ floor_id: str(rp, 'floor') }),
		create: async (data) => {
			const saved = await api_call<LayoutSaveResult<Room>>('create_room', {
				payload: roomPayload(data, null)
			});
			flashKept(saved);
			return saved;
		},
		update: async (roomId, data) => {
			const current = await api_call<Room>('get_room', { roomId });
			const saved = await api_call<LayoutSaveResult<Room>>('update_room', {
				roomId,
				payload: roomPayload(data, current)
			});
			flashKept(saved);
			return saved;
		},
		remove: (roomId) => api_call('delete_room', { roomId })
	};
	const formFields = [
		new TextField('name', 'labels.room_name', { required: true }),
		parentField('floor_id', 'labels.floor', 'floor_name', () =>
			api_call<Ref[]>('list_floor_options')
		),
		new LayoutField('booths', 'labels.booths', { help: 'admin.layout.help' })
	];
	return new CrudDefinition<unknown>({
		name: 'rooms',
		label: { singular: 'labels.room', plural: 'admin.room.list_title' },
		operations: [
			new List(
				[
					new TextField('name', 'labels.name', { sortable: true }),
					new LinkField('floor_name', 'labels.floor', {
						crud: 'floors',
						idKey: 'floor_id',
						sortable: true
					}),
					new LinkField('venue_name', 'labels.venue', {
						hideBelow: 'md',
						crud: 'venues',
						idKey: 'venue_id',
						sortable: true
					}),
					new RefListField('booths', 'labels.booths', { crud: 'booths', hideBelow: 'md' })
				],
				rowActions(ctx, 'rooms', {
					remove: ctx.isAdmin
						? deleteAction<Room>(
								(r) => r.name,
								(r) => api_call('delete_room', { roomId: r.id })
							)
						: null
				}),
				listOptions<Room>(ctx, 'rooms', 'room')
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'rooms'),
				...formOptions('room', true, (saved: Room) => saved.name)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'rooms'),
				...formOptions('room', false, (saved: Room) => saved.name)
			}),
			viewOperation<RoomWithLayout>(
				[
					new TextField('name', 'labels.name'),
					new LinkField('floor_name', 'labels.floor', { crud: 'floors', idKey: 'floor_id' }),
					new LinkField('venue_name', 'labels.venue', { crud: 'venues', idKey: 'venue_id' }),
					new LayoutField('booths', 'labels.booths')
				],
				[
					new UrlAction('labels.booth', tokenUrl(ctx, 'booths', 'new', 'room'), 'fas fa-plus', {
						buttonKind: 'outline-secondary'
					}),
					editViewAction(ctx, 'rooms')
				]
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}

// ---------------------------------------------------------------------------------------------
// Booths

export function boothPayload(data: Record<string, unknown>): BoothPayload {
	const equipment = data.available_equipment;
	return {
		name: str(data, 'name'),
		room_id: str(data, 'room_id'),
		max_number_of_participants: num(data, 'max_number_of_participants'),
		available_equipment:
			equipment && typeof equipment === 'object' && !Array.isArray(equipment)
				? (equipment as Record<string, number>)
				: {},
		allow_attendee_registration: data.allow_attendee_registration === true
	};
}

/** Room choices of the booth form: `"<venue> - <floor> - <room>"`. */
function roomLabel(booth: Record<string, unknown>): string {
	return [booth.venue_name, booth.floor_name, booth.room_name].filter(Boolean).join(' - ');
}

export function boothsCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<Booth> = {
		list: (query) => api_call<Paginated<Booth>>('list_booths', { ...query }),
		get: (boothId) => api_call<Booth>('get_booth', { boothId }),
		defaults: (rp) => ({ room_id: str(rp, 'room'), allow_attendee_registration: true }),
		create: async (data) => {
			const saved = await api_call<Booth>('create_booth', { payload: boothPayload(data) });
			return saved;
		},
		update: async (boothId, data) => {
			const saved = await api_call<Booth>('update_booth', { boothId, payload: boothPayload(data) });
			return saved;
		},
		remove: (boothId) => api_call('delete_booth', { boothId })
	};
	const formFields = [
		new TextField('name', 'labels.booth_name_or_number', { required: true }),
		new DynamicField(
			new ChoiceField('room_id', 'labels.room', { choices: [], required: true, placeholder: '' }),
			(data) => ({
				choices: withCurrentChoice(
					async () => refChoices(await api_call<Ref[]>('list_room_options')),
					str(data, 'room_id'),
					roomLabel(data)
				)
			})
		),
		new NumberField('max_number_of_participants', 'labels.max_number_of_participants', { min: 0 }),
		new CheckboxField('allow_attendee_registration', 'labels.allow_attendee_registration', {
			switch: true,
			help: 'admin.field.allow_attendee_registration.help'
		}),
		new EquipmentField('available_equipment', 'labels.available_equipment')
	];
	return new CrudDefinition<unknown>({
		name: 'booths',
		label: { singular: 'labels.booth', plural: 'admin.booth.list_title' },
		operations: [
			new List(
				[
					new TextField('name', 'labels.booth_name_or_number', { sortable: true }),
					new LinkField('room_name', 'labels.room', {
						crud: 'rooms',
						idKey: 'room_id',
						sortable: true
					}),
					new TextField('max_number_of_participants', 'labels.max_number_of_participants', {
						hideBelow: 'md',
						sortable: true
					}),
					new EquipmentField('available_equipment', 'labels.available_equipment', {
						hideBelow: 'lg'
					}),
					new BoolBadgeField('allow_attendee_registration', 'labels.allow_attendee_registration', {
						hideBelow: 'lg'
					})
				],
				rowActions(ctx, 'booths', {
					remove: ctx.isAdmin
						? deleteAction<Booth>(
								(b) => b.name,
								(b) => api_call('delete_booth', { boothId: b.id })
							)
						: null
				}),
				listOptions<Booth>(ctx, 'booths', 'booth')
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'booths'),
				...formOptions('booth', true, (saved: Booth) => saved.name)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'booths'),
				...formOptions('booth', false, (saved: Booth) => saved.name)
			}),
			viewOperation<Booth>(
				[
					new TextField('name', 'labels.booth_name_or_number'),
					new LinkField('room_name', 'labels.room', { crud: 'rooms', idKey: 'room_id' }),
					new LinkField('floor_name', 'labels.floor', { crud: 'floors', idKey: 'floor_id' }),
					new LinkField('venue_name', 'labels.venue', { crud: 'venues', idKey: 'venue_id' }),
					new TextField('max_number_of_participants', 'labels.max_number_of_participants'),
					new EquipmentField('available_equipment', 'labels.available_equipment'),
					new BoolBadgeField('allow_attendee_registration', 'labels.allow_attendee_registration')
				],
				[editViewAction(ctx, 'booths')]
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}
