import {
	CallbackAction,
	List,
	UrlAction,
	ValidationError,
	type Action,
	type CrudDefinition
} from '@orbitale/svelte-admin';
import { ForbiddenError, loadErrorKind, NotFoundError } from '@orbitale/svelte-admin';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api_call, ApiError } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { locale } from '#lib/i18n/index.ts';
import { toasts } from '#lib/toast.svelte.ts';
import { createCruds, createDashboard } from '../dashboard.ts';
import type { DynamicField } from '../fields.ts';
import { ADMIN_CRUD_OPERATIONS, ADMIN_CRUDS } from '../paths.ts';
import type { CrudContext } from './common.ts';
import { eventsCrud } from './events.ts';
import { boothsCrud, floorsCrud, roomsCrud } from './layout-cruds.ts';
import { activitiesCrud, scheduledActivitiesCrud, timeSlotsCrud } from './planning-cruds.ts';
import { usersCrud } from './users.ts';
import { venuesCrud } from './venues.ts';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));
vi.mock('#lib/confirm.svelte.ts', () => ({ confirm: vi.fn() }));

const WEB: CrudContext = { locale: 'fr', isAdmin: true, isWeb: true };
const LOCAL: CrudContext = { locale: 'fr', isAdmin: true, isWeb: false };

/** Backend double: `responses[command]` is a value or a function of the arguments. */
function backend(responses: Record<string, unknown>) {
	vi.mocked(api_call).mockImplementation(async (command: string, args?: unknown) => {
		if (!(command in responses)) {
			throw new Error(`unexpected command ${command}`);
		}
		const response = responses[command];
		return typeof response === 'function' ? response(args) : response;
	});
}

function calls(command: string): unknown[] {
	return vi
		.mocked(api_call)
		.mock.calls.filter(([name]) => name === command)
		.map(([, args]) => args);
}

function operation(crud: CrudDefinition<unknown>, name: string) {
	const found = crud.options.operations.find((op) => op.name === name);
	if (!found) {
		throw new Error(`no operation ${name}`);
	}
	return found;
}

function provide(crud: CrudDefinition<unknown>, name: string, params: Record<string, string> = {}) {
	return crud.options.stateProvider.provide(operation(crud, name), params);
}

/** The success toast of an operation: the crud toasts it itself, already translated (SA-16). */
function successMessage(crud: CrudDefinition<unknown>, name: string, result: unknown) {
	const message = operation(crud, name).options.successMessage;
	toasts.splice(0);
	expect(typeof message === 'function' ? message(result, {}) : message).toBeNull();
	return toasts.at(-1)?.message;
}

function process(
	crud: CrudDefinition<unknown>,
	name: string,
	data: Record<string, unknown>,
	params: Record<string, string> = {}
) {
	return crud.options.stateProcessor.process(data, operation(crud, name), params);
}

beforeEach(() => {
	locale.set('fr');
	toasts.splice(0);
	vi.mocked(api_call).mockReset();
});

describe('list provider (ADM-003, Q-15)', () => {
	it('maps the SvelteAdmin page, sort and search to the list command', async () => {
		backend({
			list_events: { items: [{ id: 'e1', name: 'TDC' }], total: 41, page: 2, per_page: 20 }
		});
		// `getRequestParams` nests `?sort[name]=DESC` (SvelteAdmin `parseQueryString`).
		const results = await eventsCrud(WEB).options.stateProvider.provide(
			operation(eventsCrud(WEB) as CrudDefinition<unknown>, 'list'),
			{ page: '2', sort: { name: 'DESC' }, search: ' tdc ' }
		);
		expect(calls('list_events')[0]).toMatchObject({
			page: 2,
			perPage: 20,
			sort: 'name',
			direction: 'desc',
			search: 'tdc'
		});
		expect(results).toMatchObject({ currentPage: 2, numberOfPages: 3, numberOfItems: 41 });
	});
});

describe('events (ADM-006)', () => {
	it('creates an event with the legacy defaults (BR-051) and flashes its name (BR-049)', async () => {
		const crud = eventsCrud(WEB) as CrudDefinition<unknown>;
		expect(await provide(crud, 'new')).toEqual({
			allow_activity_registration: true,
			allow_attendee_registration: true,
			is_published: false,
			is_online_event: false,
			// docs/VOLUNTEERS.md V-01: closed by default.
			allow_volunteer_registration: false
		});
		backend({ create_event: { id: 'e9', name: 'TDC' } });
		await process(crud, 'new', {
			name: 'TDC',
			description: '',
			venue_id: 'v1',
			starts_at: '2027-03-25T08:00',
			ends_at: '2027-03-26T20:00',
			allow_activity_registration: true,
			allow_attendee_registration: true,
			is_published: false,
			is_online_event: false,
			creator_ids: ['u1']
		});
		expect(calls('create_event')[0]).toEqual({
			payload: expect.objectContaining({
				name: 'TDC',
				venue_id: 'v1',
				starts_at: '2027-03-25T08:00:00',
				allow_attendee_registration: true,
				locale: null,
				creator_ids: ['u1']
			})
		});
		// BR-049: the success message names the saved entity.
		expect(toasts).toEqual([]);
		expect(successMessage(crud, 'new', { id: 'e9', name: 'TDC' })).toBe(
			'« TDC » a été créé avec succès !'
		);
		expect(successMessage(crud, 'edit', { id: 'e9', name: 'TDC' })).toBe(
			'« TDC » a été mis à jour avec succès !'
		);
	});

	it('edits an event and keeps the fields it does not display; local targets keep the creators (D-4)', async () => {
		const current = {
			id: 'e1',
			name: 'TDC',
			locale: 'fr',
			url: 'https://tdc.example',
			contact_name: 'Ash',
			contact_email: null,
			contact_phone: null,
			creator_ids: ['u7']
		};
		backend({ get_event: current, update_event: { ...current, name: 'TDC 2' } });
		await process(
			eventsCrud(LOCAL) as CrudDefinition<unknown>,
			'edit',
			{ name: 'TDC 2', venue_id: 'v1', starts_at: '', ends_at: '', creator_ids: [] },
			{ id: 'e1' }
		);
		expect(calls('update_event')[0]).toEqual({
			eventId: 'e1',
			payload: expect.objectContaining({
				name: 'TDC 2',
				locale: 'fr',
				url: 'https://tdc.example',
				contact_name: 'Ash',
				creator_ids: ['u7']
			})
		});
	});

	it('shows the backend violations on their field and reports a missing entity', async () => {
		backend({
			create_event: () => {
				throw new ApiError('validation_failed', 'invalid', 422, [
					{ field: 'payload.ends_at', message: 'La fin doit suivre le début.' }
				]);
			}
		});
		const error = await process(eventsCrud(WEB) as CrudDefinition<unknown>, 'new', {
			name: 'X'
		}).catch((e: unknown) => e);
		expect(error).toBeInstanceOf(ValidationError);
		expect((error as ValidationError).violations).toEqual([
			expect.objectContaining({ field: 'ends_at', message: 'La fin doit suivre le début.' })
		]);

		// SA-03 / SA-19: SvelteAdmin's typed errors, shown as translated messages (never the raw one).
		backend({
			get_event: ({ eventId }: { eventId: string }) => {
				throw eventId === 'nope'
					? new ApiError('not_found', 'missing', 404)
					: new ApiError('forbidden', 'errors.forbidden', 403);
			}
		});
		const events = eventsCrud(WEB) as CrudDefinition<unknown>;
		await expect(provide(events, 'view', { id: 'nope' })).rejects.toBeInstanceOf(NotFoundError);
		await expect(provide(events, 'edit', { id: 'other' })).rejects.toBeInstanceOf(ForbiddenError);
		expect(loadErrorKind(await provide(events, 'view', { id: 'other' }).catch((e) => e))).toBe(
			'forbidden'
		);
	});

	it('ignores the list sorts on columns that are not sortable (SA-04)', async () => {
		backend({ list_activities: () => ({ items: [], total: 0, page: 1, per_page: 20 }) });
		const activities = activitiesCrud(WEB);
		const list = (sort: Record<string, string>) =>
			provide(activities, 'list', { sort } as unknown as Record<string, string>);
		await list({ name: 'DESC' });
		await list({ foo: 'ASC' });
		// `needed_equipment` is a column, but not a sortable one.
		await list({ needed_equipment: 'ASC', created_at: 'ASC' });
		const sorts = calls('list_activities').map((args) => {
			const { sort, direction } = args as { sort?: string; direction?: string };
			return sort ? `${sort} ${direction}` : null;
		});
		expect(sorts).toEqual(['name desc', null, null]);
	});
});

describe('venues (ADM-004)', () => {
	const VENUE = { id: 'v1', name: 'CPC', map_image: 'data:image/png;base64,AAAA', creator_ids: [] };

	it('does not re-send an unchanged map nor an unchanged layout, and lists the kept items (Q-13)', async () => {
		backend({
			get_venue: VENUE,
			update_venue: {
				...VENUE,
				kept: [
					{
						kind: 'floor',
						id: 'f1',
						name: 'RDC',
						label: 'CPC - RDC',
						reason: 'used_by_time_slots',
						time_slots_count: 3
					}
				]
			}
		});
		await process(venuesCrud(WEB), 'edit', { name: 'CPC', city: 'Le Puy' }, { id: 'v1' });
		const payload = (calls('update_venue')[0] as { payload: Record<string, unknown> }).payload;
		expect(payload).toMatchObject({ name: 'CPC', city: 'Le Puy', address1: null });
		expect(payload).not.toHaveProperty('map_image');
		expect(payload).not.toHaveProperty('floors');
		expect(toasts.map((toast) => [toast.level, toast.message])).toEqual([
			[
				'warning',
				"Un élément retiré a été conservé car des créneaux horaires l'utilisent :\n• CPC - RDC (utilisé par 3 créneaux horaires)"
			]
		]);
	});

	it('sends a new map, a removed map and an edited layout', async () => {
		backend({ create_venue: { ...VENUE, kept: [] }, get_venue: VENUE, update_venue: VENUE });
		await process(venuesCrud(WEB), 'new', {
			name: 'CPC',
			map_image: { dataUrl: 'data:image/png;base64,BBBB', width: 10, height: 20 },
			floors: [{ id: null, name: 'RDC', rooms: [] }]
		});
		expect((calls('create_venue')[0] as { payload: unknown }).payload).toMatchObject({
			map_image: 'data:image/png;base64,BBBB',
			map_width: 10,
			map_height: 20,
			floors: [{ id: null, name: 'RDC', rooms: [] }]
		});
		await process(venuesCrud(WEB), 'edit', { name: 'CPC', map_image: null }, { id: 'v1' });
		expect((calls('update_venue')[0] as { payload: unknown }).payload).toMatchObject({
			map_image: null,
			map_width: null,
			map_height: null
		});
	});
});

describe('floors, rooms and booths (ADM-007..009)', () => {
	it('creates a floor in the preselected venue without nested rooms', async () => {
		const crud = floorsCrud(WEB);
		expect(await provide(crud, 'new', { venue: 'v1' })).toMatchObject({ venue_id: 'v1' });
		backend({ create_floor: { id: 'f1', name: 'RDC', venue_id: 'v1' } });
		await process(crud, 'new', { name: 'RDC', venue_id: 'v1' });
		expect(calls('create_floor')[0]).toEqual({ payload: { name: 'RDC', venue_id: 'v1' } });
	});

	it('cannot move an existing floor to another venue, and sends the edited rooms', async () => {
		const floor = { id: 'f1', name: 'RDC', venue_id: 'v1', rooms: [] };
		backend({ get_floor: floor, update_floor: floor, list_rooms: { items: [], total: 0 } });
		await process(
			floorsCrud(WEB),
			'edit',
			{ name: 'RDC', venue_id: 'v2', rooms: [{ id: null, name: 'Hall', booths: [] }] },
			{ id: 'f1' }
		);
		expect(calls('update_floor')[0]).toEqual({
			floorId: 'f1',
			payload: { name: 'RDC', venue_id: 'v1', rooms: [{ id: null, name: 'Hall', booths: [] }] }
		});
	});

	it('keeps the floor of an existing room, and creates a booth with its equipment', async () => {
		const room = { id: 'r1', name: 'Hall', floor_id: 'f1' };
		backend({ get_room: room, update_room: room, create_booth: { id: 'b1', name: 'T1' } });
		await process(roomsCrud(WEB), 'edit', { name: 'Hall', floor_id: 'f2' }, { id: 'r1' });
		expect(calls('update_room')[0]).toEqual({
			roomId: 'r1',
			payload: { name: 'Hall', floor_id: 'f1' }
		});
		await process(boothsCrud(WEB), 'new', {
			name: 'T1',
			room_id: 'r1',
			max_number_of_participants: '6',
			available_equipment: { Chaises: 6 },
			allow_attendee_registration: true
		});
		expect(calls('create_booth')[0]).toEqual({
			payload: {
				name: 'T1',
				room_id: 'r1',
				max_number_of_participants: 6,
				available_equipment: { Chaises: 6 },
				allow_attendee_registration: true
			}
		});
	});

	it('shows the violations of the nested layout on the layout field', async () => {
		backend({
			create_floor: () => {
				throw new ApiError('validation_failed', 'invalid', 422, [
					{ field: 'payload.rooms.0.name', message: 'Ce nom est requis.' }
				]);
			}
		});
		const error = (await process(floorsCrud(WEB), 'new', { name: 'RDC', venue_id: 'v1' }).catch(
			(e: unknown) => e
		)) as ValidationError;
		expect(error.violations).toEqual([
			expect.objectContaining({
				field: 'rooms',
				message: 'Ce nom est requis.',
				params: expect.objectContaining({ path: 'rooms.0.name' })
			})
		]);
	});
});

describe('activities, time slots and schedules (ADM-010..012)', () => {
	it('creates an activity with equipment and no maximum', async () => {
		backend({ create_activity: { id: 'a1', name: 'Jeu' } });
		await process(activitiesCrud(WEB), 'new', {
			name: 'Jeu',
			description: '',
			max_number_of_participants: '',
			needed_equipment: { Table: 1 },
			creator_ids: []
		});
		expect(calls('create_activity')[0]).toEqual({
			payload: {
				name: 'Jeu',
				description: '',
				max_number_of_participants: null,
				needed_equipment: { Table: 1 },
				creator_ids: []
			}
		});
	});

	it('shows the booth violation of a time slot on the booth field (BR-008)', async () => {
		backend({
			create_time_slot: () => {
				throw new ApiError('validation_failed', 'invalid', 422, [
					{ field: 'payload.booth_id', message: 'Ce stand est déjà occupé.' }
				]);
			}
		});
		const error = (await process(timeSlotsCrud(WEB), 'new', {
			event_id: 'e1',
			booth_id: 'b1',
			starts_at: '2027-03-25T08:00',
			ends_at: '2027-03-25T09:00'
		}).catch((e: unknown) => e)) as ValidationError;
		expect(error.violations).toEqual([
			expect.objectContaining({ field: 'booth_id', message: 'Ce stand est déjà occupé.' })
		]);
	});

	it('presets and locks the slot given by the calendar (?slot_id=)', async () => {
		expect(await provide(scheduledActivitiesCrud(WEB), 'new', { slot_id: 's1' })).toMatchObject({
			time_slot_id: 's1',
			__slot_locked: true,
			from_calendar: '1'
		});
		expect(await provide(scheduledActivitiesCrud(WEB), 'new')).toMatchObject({
			time_slot_id: '',
			__slot_locked: false
		});
	});
});

describe('users (ADM-020)', () => {
	it('creates a user with an optional password and the admin role', async () => {
		backend({ create_user: { id: 'u1', username: 'ash' } });
		await process(usersCrud(WEB), 'new', {
			username: 'ash',
			email: 'ash@example.com',
			password: '',
			is_admin: true
		});
		expect(calls('create_user')[0]).toEqual({
			payload: {
				username: 'ash',
				email: 'ash@example.com',
				password: '',
				roles: ['ROLE_USER', 'ROLE_ADMIN']
			}
		});
	});

	it('edits only the e-mail confirmation and never removes a role (BR-025)', async () => {
		const user = { id: 'u1', username: 'ash', roles: ['ROLE_USER', 'ROLE_ADMIN'] };
		backend({ get_user: user, update_user: user });
		await process(
			usersCrud(WEB),
			'edit',
			{ username: 'other', email_confirmed: true, is_admin: false },
			{ id: 'u1' }
		);
		expect(calls('update_user')[0]).toEqual({
			userId: 'u1',
			payload: { email_confirmed: true, roles: ['ROLE_USER', 'ROLE_ADMIN'] }
		});
	});
});

describe('deletions from the lists (ADM-023, Q-23, QUIRKS-2 N-03)', () => {
	const CPC = { id: 'v1', name: 'CPC' };
	const CUSTOM = { id: 'v2', name: 'Custom' };

	function list(crud: CrudDefinition<unknown>) {
		return operation(crud, 'list') as List;
	}

	function labelled(actions: Action[], label: string): CallbackAction {
		const action = actions.find((candidate) => candidate.label === label);
		if (!(action instanceof CallbackAction)) {
			throw new Error(`no callback action ${label}`);
		}
		return action;
	}

	it('deletes a venue after a confirmation naming it, and reports why it cannot be deleted', async () => {
		const remove = labelled(list(venuesCrud(WEB)).contextActions, 'common.delete');
		vi.mocked(confirm).mockResolvedValue(false);
		backend({ delete_venue: null });
		await remove.call(CPC);
		expect(confirm).toHaveBeenCalledWith('Voulez-vous vraiment supprimer « CPC » ?');
		expect(api_call).not.toHaveBeenCalled();

		vi.mocked(confirm).mockResolvedValue(true);
		await remove.call(CPC);
		expect(calls('delete_venue')).toEqual([{ venueId: 'v1' }]);
		expect(toasts.map((toast) => toast.message)).toEqual(['« CPC » a été supprimé avec succès !']);

		toasts.splice(0);
		backend({
			delete_venue: () => {
				throw new ApiError(
					'conflict',
					'errors.delete_has_dependents',
					409,
					[],
					[{ kind: 'event', count: 2 }]
				);
			}
		});
		await remove.call(CPC);
		expect(toasts.map((toast) => [toast.level, toast.message])).toEqual([
			['danger', expect.stringMatching(/il est encore utilisé par 2 évènements\.$/)]
		]);
	});

	it('hides the delete and batch delete actions from non-admins (VenueVoter::CAN_DELETE_VENUE)', () => {
		const venues = list(venuesCrud({ ...WEB, isAdmin: false }));
		expect(venues.contextActions.map((action) => action.label)).not.toContain('common.delete');
		expect(venues.options.batchActions).toEqual([]);
	});

	it('batch deletes the selected rows with one confirmation naming them, and reports refusals', async () => {
		const batch = list(venuesCrud(WEB)).options.batchActions[0] as CallbackAction;
		vi.mocked(confirm).mockResolvedValue(false);
		await batch.call([CUSTOM, CPC]);
		expect(confirm).toHaveBeenCalledWith(
			'Voulez-vous vraiment supprimer les 2 éléments sélectionnés ?',
			{ details: ['Custom', 'CPC'] }
		);
		expect(api_call).not.toHaveBeenCalled();

		vi.mocked(confirm).mockResolvedValue(true);
		backend({
			delete_many: {
				deleted: ['v2'],
				refused: [
					{
						id: 'v1',
						code: 'conflict',
						message: 'errors.delete_has_dependents',
						blocking: [{ kind: 'event', count: 2 }]
					}
				]
			}
		});
		await batch.call([CUSTOM, CPC]);
		expect(calls('delete_many')).toEqual([{ entity: 'venue', ids: ['v2', 'v1'] }]);
		expect(toasts.map((toast) => [toast.level, toast.message])).toEqual([
			['success', 'Un élément supprimé avec succès !'],
			[
				'danger',
				expect.stringMatching(
					/« CPC » n'a pas été supprimé.*il est encore utilisé par 2 évènements\./
				)
			]
		]);
	});
});

describe('view pages and dependent fields', () => {
	function viewActions(crud: CrudDefinition<unknown>) {
		return (operation(crud, 'view').options.actions ?? []) as Action[];
	}

	function shown(actions: Action[], item: unknown): string[] {
		return actions
			.filter((action) => action.options.visible?.(item) ?? true)
			.map((action) => action.label);
	}

	it('offers accept/reject only on proposals waiting for a decision (ScheduledActivity::canChangeState)', () => {
		const crud = scheduledActivitiesCrud(WEB);
		const pending = { id: 's1', event_id: 'e1', can_change_state: true };
		const decided = { ...pending, can_change_state: false };
		for (const actions of [viewActions(crud), operation(crud, 'list').contextActions]) {
			expect(shown(actions, pending)).toEqual(
				expect.arrayContaining([
					'schedule.list.confirm_accept_short',
					'schedule.list.confirm_reject_short'
				])
			);
			expect(shown(actions, decided)).not.toContain('schedule.list.confirm_accept_short');
			expect(shown(actions, decided)).not.toContain('schedule.list.confirm_reject_short');
		}
		const calendar = viewActions(crud).find((action) => action.label === 'labels.calendar');
		expect((calendar as UrlAction).url(pending)).toBe('/fr/admin/calendar/e1');
	});

	it('titles the view with the entity and links its actions to it', () => {
		const crud = eventsCrud(WEB) as CrudDefinition<unknown>;
		const view = operation(crud, 'view');
		const event = { id: 'e1', name: 'TDC', slug: 'tdc', is_published: false };
		expect((view.options.title as (item: unknown) => string)(event)).toBe('TDC');
		const actions = viewActions(crud);
		expect(shown(actions, event)).not.toContain('admin.event.public_page');
		expect(shown(actions, { ...event, is_published: true })).toContain('admin.event.public_page');
		const urls = Object.fromEntries(
			actions.map((action) => [action.label, (action as UrlAction).url(event)])
		);
		expect(urls).toMatchObject({
			'labels.calendar': '/fr/admin/calendar/e1',
			'labels.time_slot': '/fr/admin/time-slots/new?event=e1',
			'common.edit': '/fr/admin/events/edit/e1'
		});
		expect(urls['admin.event.public_page']).toBe('/evenement/tdc');
	});

	it("offers the booths of the time slot's event, its own booth while its event is selected", async () => {
		backend({
			list_event_booth_options: ({ eventId }: { eventId: string }) => [
				{ id: `b-${eventId}`, name: 'T1', label: `CPC - Hall - T1 (${eventId})`, venue_id: 'v1' }
			]
		});
		const booth = operation(timeSlotsCrud(WEB), 'edit').fields.find(
			(field) => field.name === 'booth_id'
		) as unknown as DynamicField;
		expect(booth.dependsOn).toEqual(['event_id']);
		const initial = { event_id: 'e1', booth_id: 'old', booth_label: 'Old booth' };
		expect(booth.derive({ ...initial, event_id: '' }, initial)).toMatchObject({ disabled: true });
		const own = booth.derive(initial, initial);
		expect(await (own.choices as () => Promise<unknown>)()).toEqual([
			{ value: 'old', label: 'Old booth' },
			{ value: 'b-e1', label: 'CPC - Hall - T1 (e1)' }
		]);
		const other = booth.derive({ ...initial, event_id: 'e2' }, initial);
		expect(await (other.choices as () => Promise<unknown>)()).toEqual([
			{ value: 'b-e2', label: 'CPC - Hall - T1 (e2)' }
		]);
	});

	it('declares the operations of every crud in paths.ts (SA-06: other operations are 404)', () => {
		const cruds = createCruds(WEB);
		expect(cruds.map((crud) => crud.name).sort()).toEqual([...ADMIN_CRUDS].sort());
		for (const crud of cruds) {
			expect(crud.options.operations.map((op) => op.name).sort()).toEqual(
				[...ADMIN_CRUD_OPERATIONS[crud.name as keyof typeof ADMIN_CRUD_OPERATIONS]].sort()
			);
		}
	});

	it('puts the ids in the path of every back-office URL (round 5)', () => {
		const dashboard = createDashboard(WEB);
		expect(dashboard.operationUrl('venues', 'view', { id: 'v1' })).toBe('/fr/admin/venues/view/v1');
		expect(dashboard.operationUrl('venues', 'list')).toBe('/fr/admin/venues/list');
		const venues = operation(dashboard.findCrud('venues') as CrudDefinition<unknown>, 'list');
		const rowLink = (venues.options as { rowLink: UrlAction }).rowLink;
		expect(rowLink.url({ id: 'a b' })).toBe('/fr/admin/venues/view/a%20b');
	});
});
