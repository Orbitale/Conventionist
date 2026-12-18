import {
	CheckboxField,
	ChoiceField,
	Columns,
	CrudDefinition,
	DateTimeField,
	Edit,
	List,
	New,
	TextareaField,
	TextField,
	UrlAction
} from '@orbitale/svelte-admin';
import { api_call } from '#lib/api.ts';
import { paths } from '#lib/components/public/paths.ts';
import type { Event, EventPayload, Paginated, Ref } from '#lib/types.ts';
import { fromDateTimeInput, toDateTimeInput } from '#lib/utils/format.ts';
import { createProcessor, createProvider, type CrudBackend } from '../crud-api.ts';
import {
	BoolBadgeField,
	DynamicField,
	LinkField,
	MultilineField,
	RefListField
} from '../fields.ts';
import { adminItemUrl } from '../paths.ts';
import {
	batchDeleteAction,
	calendarUrl,
	creatorsField,
	dateTimeFormatter,
	deleteAction,
	newAction,
	redirectToView,
	formOptions,
	refChoices,
	rowActions,
	str,
	strings,
	volunteeringUrl,
	withCurrentChoice,
	type CrudContext
} from './common.ts';
import { editViewAction, tokenUrl, viewOperation } from './view-actions.ts';

/** Form values of the event form (ADM-003, OQ-010: `is_published` editable). */
type EventForm = Record<string, unknown>;

function toForm(event: Event): EventForm {
	return {
		...event,
		starts_at: toDateTimeInput(event.starts_at),
		ends_at: toDateTimeInput(event.ends_at)
	};
}

/** Typed form data → `EventPayload`; fields not in the form are kept from `current`. */
export function eventPayload(
	data: EventForm,
	current: Event | null,
	withCreators: boolean
): EventPayload {
	return {
		name: str(data, 'name'),
		description: str(data, 'description'),
		venue_id: str(data, 'venue_id'),
		is_online_event: data.is_online_event === true,
		starts_at: fromDateTimeInput(str(data, 'starts_at')),
		ends_at: fromDateTimeInput(str(data, 'ends_at')),
		allow_activity_registration: data.allow_activity_registration === true,
		allow_attendee_registration: data.allow_attendee_registration === true,
		is_published: data.is_published === true,
		allow_volunteer_registration: data.allow_volunteer_registration === true,
		locale: current?.locale ?? null,
		url: current?.url ?? null,
		contact_name: current?.contact_name ?? null,
		contact_email: current?.contact_email ?? null,
		contact_phone: current?.contact_phone ?? null,
		creator_ids: withCreators ? strings(data, 'creator_ids') : (current?.creator_ids ?? [])
	};
}

export function eventsCrud(ctx: CrudContext): CrudDefinition<Event> {
	const backend: CrudBackend<Event, EventForm> = {
		list: (query) => api_call<Paginated<Event>>('list_events', { ...query }),
		get: (eventId) => api_call<Event>('get_event', { eventId }),
		toForm,
		// BR-051 defaults.
		defaults: () => ({
			allow_activity_registration: true,
			allow_attendee_registration: true,
			is_published: false,
			is_online_event: false,
			allow_volunteer_registration: false
		}),
		create: async (data) => {
			const saved = await api_call<Event>('create_event', {
				payload: eventPayload(data, null, ctx.isWeb)
			});
			return saved;
		},
		update: async (eventId, data) => {
			const current = await api_call<Event>('get_event', { eventId });
			const saved = await api_call<Event>('update_event', {
				eventId,
				payload: eventPayload(data, current, ctx.isWeb)
			});
			return saved;
		},
		remove: (eventId) => api_call('delete_event', { eventId })
	};

	const formatDate = dateTimeFormatter(ctx);
	const venueField = new DynamicField(
		new ChoiceField('venue_id', 'labels.venue', { choices: [], required: true, placeholder: '' }),
		(data) => ({
			choices: withCurrentChoice(
				async () => refChoices(await api_call<Ref[]>('list_venue_options')),
				str(data, 'venue_id'),
				str(data, 'venue_name')
			)
		})
	);

	const formFields = [
		new Columns('event', '', [
			{
				name: 'general',
				label: 'fieldset.general',
				size: 6,
				fields: [
					new TextField('name', 'labels.name', { required: true }),
					new TextareaField('description', 'labels.description', { rows: 6 }),
					venueField,
					...(ctx.isWeb ? [creatorsField()] : []),
					new CheckboxField('is_online_event', 'labels.is_online_event')
				]
			},
			{
				name: 'dates',
				label: 'fieldset.dates',
				size: 6,
				fields: [
					new DateTimeField('starts_at', 'labels.starts_at', { required: true }),
					new DateTimeField('ends_at', 'labels.ends_at', { required: true }),
					new CheckboxField('allow_activity_registration', 'labels.allow_activity_registration', {
						switch: true,
						help: 'admin.field.allow_activity_registration.help'
					}),
					new CheckboxField('allow_attendee_registration', 'labels.allow_attendee_registration', {
						switch: true,
						help: 'admin.field.allow_attendee_registration.help'
					}),
					new CheckboxField('is_published', 'labels.published', {
						switch: true,
						help: 'admin.event.published_help'
					}),
					new CheckboxField('allow_volunteer_registration', 'labels.allow_volunteer_registration', {
						switch: true,
						help: 'admin.field.allow_volunteer_registration.help'
					})
				]
			}
		])
	];

	const remove = ctx.isAdmin
		? deleteAction<Event>(
				(event) => event.name,
				(event) => api_call('delete_event', { eventId: event.id })
			)
		: null;

	return new CrudDefinition<Event>({
		name: 'events',
		label: { singular: 'labels.event', plural: 'admin.event.list_title' },
		minStateLoadingTimeMs: 0,
		operations: [
			new List(
				[
					new TextField('name', 'labels.name', { sortable: true }),
					new LinkField('venue_name', 'labels.venue', {
						crud: 'venues',
						idKey: 'venue_id',
						hideBelow: 'md'
					}),
					...(ctx.isWeb
						? [new RefListField('creators', 'labels.creators', { crud: null, hideBelow: 'lg' })]
						: []),
					new TextField('starts_at', 'labels.starts_at', { sortable: true, formatter: formatDate }),
					new TextField('ends_at', 'labels.ends_at', {
						sortable: true,
						formatter: formatDate,
						hideBelow: 'md'
					}),
					new BoolBadgeField('is_published', 'labels.published', { hideBelow: 'lg' }),
					new BoolBadgeField('is_online_event', 'labels.is_online_event', { hideBelow: 'xxl' }),
					new BoolBadgeField('allow_activity_registration', 'labels.allow_activity_registration', {
						hideBelow: 'xxl'
					}),
					new BoolBadgeField('allow_attendee_registration', 'labels.allow_attendee_registration', {
						hideBelow: 'xxl'
					})
				],
				rowActions(ctx, 'events', {
					extra: [
						new UrlAction('labels.calendar', calendarUrl(ctx, ':id'), 'fas fa-timeline', {
							buttonKind: 'outline-secondary'
						})
					],
					remove
				}),
				{
					// The list heading is the section name, as in the earlier admin.
					title: 'admin.event.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'events')],
					batchActions: ctx.isAdmin ? [batchDeleteAction<Event>('event', (e) => e.name)] : [],
					rowLink: new UrlAction('common.view', adminItemUrl(ctx.locale, 'events', 'view')),
					itemLabel: (item: unknown) => (item as Event).name
				}
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'events'),
				...formOptions('event', true, (saved: Event) => saved.name)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'events'),
				...formOptions('event', false, (saved: Event) => saved.name)
			}),
			viewOperation<Event>(
				[
					new TextField('name', 'labels.name'),
					new TextField('slug', 'admin.event.slug'),
					new MultilineField('description', 'labels.description'),
					new LinkField('venue_name', 'labels.venue', { crud: 'venues', idKey: 'venue_id' }),
					...(ctx.isWeb ? [new RefListField('creators', 'labels.creators', { crud: null })] : []),
					new TextField('starts_at', 'labels.starts_at', { formatter: formatDate }),
					new TextField('ends_at', 'labels.ends_at', { formatter: formatDate }),
					new BoolBadgeField('is_online_event', 'labels.is_online_event'),
					new BoolBadgeField('is_published', 'labels.published'),
					new BoolBadgeField('allow_activity_registration', 'labels.allow_activity_registration'),
					new BoolBadgeField('allow_attendee_registration', 'labels.allow_attendee_registration'),
					new BoolBadgeField('allow_volunteer_registration', 'labels.allow_volunteer_registration'),
					new TextField('created_at', 'labels.created_at', { formatter: formatDate }),
					new TextField('updated_at', 'labels.updated_at', { formatter: formatDate })
				],
				[
					new UrlAction(
						'admin.event.public_page',
						paths.event(ctx.locale, 'SLUG').replace('SLUG', ':slug'),
						'fas fa-globe',
						{
							buttonKind: 'outline-secondary',
							appendIdentifier: false,
							visible: (item) => (item as Event).is_published
						}
					),
					new UrlAction('labels.calendar', calendarUrl(ctx, ':id'), 'fas fa-timeline', {
						buttonKind: 'outline-secondary'
					}),
					new UrlAction('volunteering.title', volunteeringUrl(ctx, ':id'), 'fas fa-people-group', {
						buttonKind: 'outline-secondary'
					}),
					new UrlAction(
						'labels.time_slot',
						tokenUrl(ctx, 'time-slots', 'new', 'event'),
						'fas fa-plus',
						{ buttonKind: 'outline-secondary' }
					),
					editViewAction(ctx, 'events')
				]
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}
