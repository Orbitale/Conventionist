import {
	CallbackAction,
	CheckboxField,
	ChoiceField,
	CrudDefinition,
	DateTimeField,
	Edit,
	HiddenField,
	List,
	New,
	NumberField,
	TextareaField,
	TextField,
	UrlAction,
	type Action
} from '@orbitale/svelte-admin';
import { api_call } from '#lib/api.ts';
import { shortBoothLabel, slotLabel } from '#lib/components/schedules/slotLabel.ts';
import type {
	Activity,
	ActivityPayload,
	Attendee,
	BoothOption,
	Paginated,
	Ref,
	ScheduledActivity,
	ScheduledActivityPayload,
	TimeSlot,
	TimeSlotOption,
	TimeSlotPayload
} from '#lib/types.ts';
import { SCHEDULED_ACTIVITY_STATES } from '#lib/types.ts';
import { fromDateTimeInput, toDateTimeInput } from '#lib/utils/format.ts';
import { createProcessor, createProvider, listFilter, type CrudBackend } from '../crud-api.ts';
import {
	AttendeesField,
	BoolBadgeField,
	ChoiceFilter,
	DynamicField,
	LinkField,
	MultilineField,
	RefListField,
	StateBadgeField
} from '../fields.ts';
import { listAll } from '../options.ts';
import { adminItemUrl, adminUrl } from '../paths.ts';
import { decideSchedule } from '../schedules.ts';
import {
	batchDeleteAction,
	calendarUrl,
	creatorsField,
	dateTimeFormatter,
	deleteAction,
	EquipmentField,
	newAction,
	num,
	redirectToView,
	formOptions,
	refChoices,
	rowActions,
	str,
	strings,
	translate,
	withCurrentChoice,
	type CrudContext
} from './common.ts';
import { editViewAction, tokenUrl, viewOperation } from './view-actions.ts';

function equipmentOf(data: Record<string, unknown>, key: string): Record<string, number> {
	const value = data[key];
	return value && typeof value === 'object' && !Array.isArray(value)
		? (value as Record<string, number>)
		: {};
}

const eventChoices = async () => refChoices(await api_call<Ref[]>('list_event_options'));

/** Booth choices of a time slot event (`list_event_booth_options`), plus the slot's current booth. */
function boothChoices(eventId: string, currentId: string, currentLabel: string) {
	if (!eventId) {
		return async () => [];
	}
	return withCurrentChoice(
		async () =>
			refChoices(
				(await api_call<BoothOption[]>('list_event_booth_options', { eventId })).map((booth) => ({
					id: booth.id,
					name: booth.label ?? booth.name
				}))
			),
		currentId,
		currentLabel
	);
}

// ---------------------------------------------------------------------------------------------
// Activities (ADM-010)

export function activityPayload(
	data: Record<string, unknown>,
	current: Activity | null,
	withCreators: boolean
): ActivityPayload {
	return {
		name: str(data, 'name'),
		description: str(data, 'description'),
		max_number_of_participants: num(data, 'max_number_of_participants'),
		needed_equipment: equipmentOf(data, 'needed_equipment'),
		creator_ids: withCreators ? strings(data, 'creator_ids') : (current?.creator_ids ?? [])
	};
}

export function activitiesCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<Activity> = {
		list: (query) => api_call<Paginated<Activity>>('list_activities', { ...query }),
		get: (activityId) => api_call<Activity>('get_activity', { activityId }),
		create: async (data) => {
			const saved = await api_call<Activity>('create_activity', {
				payload: activityPayload(data, null, ctx.isWeb)
			});
			return saved;
		},
		update: async (activityId, data) => {
			const current = await api_call<Activity>('get_activity', { activityId });
			const saved = await api_call<Activity>('update_activity', {
				activityId,
				payload: activityPayload(data, current, ctx.isWeb)
			});
			return saved;
		},
		remove: (activityId) => api_call('delete_activity', { activityId })
	};
	const formatDate = dateTimeFormatter(ctx);
	const formFields = [
		new TextField('name', 'labels.name', { required: true }),
		new NumberField('max_number_of_participants', 'labels.max_number_of_participants', { min: 0 }),
		new TextareaField('description', 'labels.description', { rows: 6 }),
		...(ctx.isWeb ? [creatorsField()] : []),
		new EquipmentField('needed_equipment', 'labels.needed_equipment', {
			help: 'activity.form.equipment.help'
		})
	];
	return new CrudDefinition<unknown>({
		name: 'activities',
		label: { singular: 'labels.activity', plural: 'admin.activity.list_title' },
		operations: [
			new List(
				[
					new TextField('name', 'labels.name', { sortable: true }),
					new TextField('max_number_of_participants', 'labels.max_number_of_participants', {
						hideBelow: 'md',
						sortable: true
					}),
					...(ctx.isWeb
						? [new RefListField('creators', 'labels.creators', { crud: null, hideBelow: 'lg' })]
						: []),
					new EquipmentField('needed_equipment', 'labels.needed_equipment', { hideBelow: 'md' })
				],
				rowActions(ctx, 'activities', {
					// OQ-008 (D-2): delete is admin-only like every other crud.
					remove: ctx.isAdmin
						? deleteAction<Activity>(
								(a) => a.name,
								(a) => api_call('delete_activity', { activityId: a.id })
							)
						: null
				}),
				{
					// The list heading is the section name, as in the earlier admin.
					title: 'admin.activity.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'activities')],
					batchActions: ctx.isAdmin
						? [batchDeleteAction<Activity>('activity', (activity) => activity.name)]
						: [],
					rowLink: new UrlAction('common.view', adminItemUrl(ctx.locale, 'activities', 'view')),
					itemLabel: (item: unknown) => (item as Activity).name
				}
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'activities'),
				...formOptions('activity', true, (saved: Activity) => saved.name)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'activities'),
				...formOptions('activity', false, (saved: Activity) => saved.name)
			}),
			viewOperation<Activity>(
				[
					new TextField('name', 'labels.name'),
					new TextField('max_number_of_participants', 'labels.max_number_of_participants'),
					new MultilineField('description', 'labels.description'),
					...(ctx.isWeb ? [new RefListField('creators', 'labels.creators', { crud: null })] : []),
					new EquipmentField('needed_equipment', 'labels.needed_equipment'),
					new TextField('created_at', 'labels.created_at', { formatter: formatDate }),
					new TextField('updated_at', 'labels.updated_at', { formatter: formatDate })
				],
				[editViewAction(ctx, 'activities')]
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}

// ---------------------------------------------------------------------------------------------
// Time slots (ADM-011, OQ-013: `is_open` editable)

export function timeSlotPayload(data: Record<string, unknown>): TimeSlotPayload {
	return {
		event_id: str(data, 'event_id'),
		booth_id: str(data, 'booth_id'),
		starts_at: fromDateTimeInput(str(data, 'starts_at')),
		ends_at: fromDateTimeInput(str(data, 'ends_at')),
		is_open: data.is_open === true,
		available_equipment: equipmentOf(data, 'available_equipment')
	};
}

export function timeSlotsCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<TimeSlot> = {
		list: (query, rp) => {
			const eventId = listFilter(rp, 'event');
			return api_call<Paginated<TimeSlot>>('list_time_slots', {
				...query,
				...(eventId ? { eventId } : {})
			});
		},
		get: (timeSlotId) => api_call<TimeSlot>('get_time_slot', { timeSlotId }),
		toForm: (slot) => ({
			...slot,
			starts_at: toDateTimeInput(slot.starts_at),
			ends_at: toDateTimeInput(slot.ends_at)
		}),
		defaults: (rp) => ({ event_id: str(rp, 'event'), is_open: true }),
		create: async (data) => {
			const saved = await api_call<TimeSlot>('create_time_slot', {
				payload: timeSlotPayload(data)
			});
			return saved;
		},
		update: async (timeSlotId, data) => {
			const saved = await api_call<TimeSlot>('update_time_slot', {
				timeSlotId,
				payload: timeSlotPayload(data)
			});
			return saved;
		},
		remove: (timeSlotId) => api_call('delete_time_slot', { timeSlotId })
		// The booth select belongs to the event + booth field.
	};
	const formatDate = dateTimeFormatter(ctx);
	const formFields = [
		new DynamicField(
			new ChoiceField('event_id', 'labels.event', { choices: [], required: true, placeholder: '' }),
			(data) => ({
				choices: withCurrentChoice(eventChoices, str(data, 'event_id'), str(data, 'event_name'))
			})
		),
		// ADM-011: the booths of the selected event's venue, reloaded when the event changes (the
		// fields receive the live form values).
		new DynamicField(
			new ChoiceField('booth_id', 'labels.booth', { choices: [], required: true, placeholder: '' }),
			// The slot's own booth is offered while its event is selected.
			(data, initial) => {
				const eventId = str(data, 'event_id');
				const own = eventId === str(initial, 'event_id');
				return {
					choices: boothChoices(
						eventId,
						own ? str(initial, 'booth_id') : '',
						own ? str(initial, 'booth_label') : ''
					),
					disabled: !eventId
				};
			},
			{ dependsOn: ['event_id'] }
		),
		new DateTimeField('starts_at', 'labels.starts_at', { required: true }),
		new DateTimeField('ends_at', 'labels.ends_at', { required: true }),
		new CheckboxField('is_open', 'labels.open', {
			switch: true,
			help: 'admin.time_slot.open_help'
		}),
		new EquipmentField('available_equipment', 'labels.available_equipment')
	];
	const nameOf = (slot: TimeSlot) => slotLabel(slot, ctx.locale);
	return new CrudDefinition<unknown>({
		name: 'time-slots',
		label: { singular: 'labels.time_slot', plural: 'admin.time_slot.list_title' },
		operations: [
			new List(
				[
					new TextField('starts_at', 'labels.starts_at', { sortable: true, formatter: formatDate }),
					new TextField('ends_at', 'labels.ends_at', {
						sortable: true,
						formatter: formatDate,
						hideBelow: 'sm'
					}),
					new LinkField('event_name', 'labels.event', {
						hideBelow: 'md',
						crud: 'events',
						idKey: 'event_id',
						sortable: true
					}),
					// Q-18: the booth tells the rows apart (short label, full one as title).
					new TextField('booth_name', 'labels.booth', {
						sortable: true,
						formatter: (_value, entity) => shortBoothLabel(String(entity.booth_label ?? ''))
					}),
					new BoolBadgeField('is_open', 'labels.open', { hideBelow: 'lg' }),
					new TextField('scheduled_activities_count', 'labels.scheduled_activities', {
						hideBelow: 'lg'
					}),
					new EquipmentField('available_equipment', 'labels.available_equipment', {
						hideBelow: 'xl'
					})
				],
				rowActions(ctx, 'time-slots', {
					remove: ctx.isAdmin
						? deleteAction<TimeSlot>(nameOf, (slot) =>
								api_call('delete_time_slot', { timeSlotId: slot.id })
							)
						: null
				}),
				{
					// The list heading is the section name, as in the earlier admin.
					title: 'admin.time_slot.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'time-slots')],
					batchActions: ctx.isAdmin ? [batchDeleteAction<TimeSlot>('time_slot', nameOf)] : [],
					rowLink: new UrlAction('common.view', adminItemUrl(ctx.locale, 'time-slots', 'view')),
					itemLabel: (item: unknown) => nameOf(item as TimeSlot),
					filters: [
						new ChoiceFilter('event', 'labels.event', {
							placeholder: 'admin.filters.all_events',
							choices: eventChoices
						})
					]
				}
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'time-slots'),
				...formOptions('time_slot', true, (saved: TimeSlot) => slotLabel(saved, ctx.locale))
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'time-slots'),
				...formOptions('time_slot', false, (saved: TimeSlot) => slotLabel(saved, ctx.locale))
			}),
			viewOperation<TimeSlot>(
				[
					new LinkField('event_name', 'labels.event', { crud: 'events', idKey: 'event_id' }),
					new TextField('booth_label', 'labels.booth'),
					new TextField('starts_at', 'labels.starts_at', { formatter: formatDate }),
					new TextField('ends_at', 'labels.ends_at', { formatter: formatDate }),
					new BoolBadgeField('is_open', 'labels.open'),
					new BoolBadgeField('closed_for_planning', 'admin.time_slot.closed_for_planning'),
					new TextField('scheduled_activities_count', 'labels.scheduled_activities'),
					new EquipmentField('available_equipment', 'labels.available_equipment')
				],
				[
					new UrlAction(
						'calendar.modal.add_schedule_to_timeslot',
						tokenUrl(ctx, 'scheduled-activities', 'new', 'slot_id'),
						'fas fa-plus',
						{
							buttonKind: 'outline-secondary',
							visible: (item) => !(item as TimeSlot).closed_for_planning
						}
					),
					editViewAction(ctx, 'time-slots')
				],
				nameOf
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}

// ---------------------------------------------------------------------------------------------
// Scheduled activities (ADM-012 creation only; accept/reject ADM-013/014)

type ScheduleView = ScheduledActivity & { attendees: Attendee[] | null; slot: string };

/** Accept / reject (with the preview of the proposals accepting rejects, Q-24). */
function decisionAction(decision: 'accept' | 'reject', compact: boolean): Action {
	return new CallbackAction(
		`schedule.list.confirm_${decision}_short`,
		decision === 'accept' ? 'fas fa-check' : 'fas fa-xmark',
		async (item?: unknown) => {
			const schedule = item as ScheduledActivity | undefined;
			if (schedule) {
				await decideSchedule(schedule.id, decision);
			}
		},
		{
			buttonKind: `${compact ? 'outline-' : ''}${decision === 'accept' ? 'success' : 'danger'}`,
			// Only for proposals still waiting for a decision (ScheduledActivity::canChangeState).
			visible: (item: unknown) => !!(item as ScheduledActivity | undefined)?.can_change_state
		}
	);
}

export function scheduledActivitiesCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<ScheduledActivity | ScheduleView> = {
		list: (query, rp) => {
			const eventId = listFilter(rp, 'event');
			const state = listFilter(rp, 'state');
			return api_call<Paginated<ScheduledActivity>>('list_scheduled_activities', {
				...query,
				...(eventId ? { eventId } : {}),
				...((SCHEDULED_ACTIVITY_STATES as readonly string[]).includes(state) ? { state } : {})
			});
		},
		get: async (scheduledActivityId) => {
			const [schedule, attendees] = await Promise.all([
				api_call<ScheduledActivity>('get_scheduled_activity', { scheduledActivityId }),
				listAll<Attendee>('list_attendees', { scheduledActivityId }).catch(() => null)
			]);
			return { ...schedule, attendees, slot: slotLabel(schedule, ctx.locale) };
		},
		defaults: (rp) => ({
			time_slot_id: str(rp, 'slot_id'),
			__slot_locked: !!str(rp, 'slot_id'),
			from_calendar: str(rp, 'slot_id') ? '1' : ''
		}),
		create: async (data) => {
			const payload: ScheduledActivityPayload = {
				activity_id: str(data, 'activity_id'),
				time_slot_id: str(data, 'time_slot_id')
			};
			const saved = await api_call<ScheduledActivity>('create_scheduled_activity', { payload });
			return saved;
		}
	};
	const formatDate = dateTimeFormatter(ctx);
	const formFields = [
		new ChoiceField('activity_id', 'labels.activity', {
			required: true,
			placeholder: '',
			choices: async () => refChoices(await api_call<Ref[]>('list_activity_options'))
		}),
		new DynamicField(
			new ChoiceField('time_slot_id', 'labels.time_slot', {
				required: true,
				placeholder: '',
				choices: async () =>
					(await api_call<TimeSlotOption[]>('list_time_slot_options')).map((slot) => ({
						value: slot.id,
						label: `${slot.event_name} - ${slotLabel(slot, ctx.locale)}`
					}))
			}),
			// ADM-012: `?slot_id=` presets the slot and locks it.
			(data) => ({ disabled: data.__slot_locked === true })
		),
		// Coming from the calendar (`?slot_id=`): go back there after saving.
		new HiddenField('from_calendar')
	];
	return new CrudDefinition<unknown>({
		name: 'scheduled-activities',
		label: { singular: 'labels.scheduled_activity', plural: 'admin.scheduled_activity.list_title' },
		operations: [
			new List(
				[
					new StateBadgeField('state', 'labels.state', { sortable: true }),
					new TextField('activity_name', 'labels.activity', { sortable: true }),
					new TextField('event_name', 'labels.event', {
						hideBelow: 'md',
						formatter: (value) => String(value ?? '')
					}),
					new TextField('starts_at', 'labels.time_slot', {
						hideBelow: 'lg',
						sortable: true,
						formatter: (_value, entity) =>
							slotLabel(entity as unknown as ScheduledActivity, ctx.locale)
					}),
					new TextField('submitted_by_username', 'labels.submitted_by', { hideBelow: 'xl' }),
					new TextField('created_at', 'labels.created_at', {
						hideBelow: 'xl',
						sortable: true,
						formatter: formatDate
					})
				],
				[
					new UrlAction(
						'common.view',
						adminItemUrl(ctx.locale, 'scheduled-activities', 'view'),
						'fas fa-eye',
						{ buttonKind: 'outline-secondary' }
					),
					decisionAction('accept', true),
					decisionAction('reject', true),
					new UrlAction('labels.calendar', calendarUrl(ctx, ':event_id'), 'fas fa-timeline', {
						buttonKind: 'outline-secondary',
						appendIdentifier: false
					})
				],
				{
					// The list heading is the section name, as in the earlier admin.
					title: 'admin.scheduled_activity.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'scheduled-activities')],
					rowLink: new UrlAction(
						'common.view',
						adminItemUrl(ctx.locale, 'scheduled-activities', 'view')
					),
					itemLabel: (item: unknown) => (item as ScheduledActivity).activity_name,
					filters: [
						new ChoiceFilter('event', 'labels.event', {
							placeholder: 'admin.filters.all_events',
							choices: eventChoices
						}),
						new ChoiceFilter('state', 'labels.state', {
							placeholder: 'admin.filters.all_states',
							choices: async () =>
								SCHEDULED_ACTIVITY_STATES.map((state) => ({
									value: state,
									label: translate()(`scheduled_activity.state.${state}`)
								}))
						})
					]
				}
			),
			new New(formFields, [], {
				// ADM-012: back to the calendar when coming from it (`?slot_id=`).
				redirectTo: (result, _operation, data) => {
					const saved = result as ScheduledActivity | null;
					const fromCalendar = (data as Record<string, unknown> | null)?.from_calendar === '1';
					return saved && fromCalendar
						? calendarUrl(ctx, saved.event_id)
						: adminUrl(ctx.locale, 'scheduled-activities');
				},
				...formOptions(
					'scheduled_activity',
					true,
					(saved: ScheduledActivity) => saved.activity_name
				)
			}),
			viewOperation<ScheduleView>(
				[
					new StateBadgeField('state', 'labels.state'),
					new LinkField('activity_name', 'labels.activity', {
						crud: 'activities',
						idKey: 'activity_id'
					}),
					new LinkField('event_name', 'labels.event', { crud: 'events', idKey: 'event_id' }),
					new LinkField('slot', 'labels.time_slot', { crud: 'time-slots', idKey: 'time_slot_id' }),
					new TextField('submitted_by_username', 'labels.submitted_by'),
					new TextField('created_at', 'labels.created_at', { formatter: formatDate }),
					new TextField('updated_at', 'labels.updated_at', { formatter: formatDate }),
					new AttendeesField('attendees', 'labels.attendees')
				],
				[
					decisionAction('accept', false),
					decisionAction('reject', false),
					new UrlAction('labels.calendar', calendarUrl(ctx, ':event_id'), 'fas fa-timeline', {
						buttonKind: 'outline-secondary',
						appendIdentifier: false
					})
				],
				(schedule) => schedule.activity_name
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}
