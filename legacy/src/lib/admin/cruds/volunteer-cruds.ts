import {
	AutocompleteField,
	CheckboxField,
	ChoiceField,
	CrudDefinition,
	DateTimeField,
	Edit,
	EmailField,
	List,
	New,
	NumberField,
	TextareaField,
	TextField,
	UrlAction,
	type Choice
} from '@orbitale/svelte-admin';
import { api_call } from '#lib/api.ts';
import type {
	BoothOption,
	Paginated,
	Ref,
	TimeSlotOption,
	Volunteer,
	VolunteerPayload,
	VolunteerPost,
	VolunteerPostPayload,
	VolunteerShift,
	VolunteerShiftPayload,
	VolunteerStatus,
	VolunteerTeam,
	VolunteerTeamPayload
} from '#lib/types.ts';
import { VOLUNTEER_STATUSES } from '#lib/types.ts';
import {
	formatDateTime,
	formatDateTimeRange,
	fromDateTimeInput,
	toDateTimeInput
} from '#lib/utils/format.ts';
import { formatMinutes } from '#lib/volunteering/planning.ts';
import { createProcessor, createProvider, listFilter, type CrudBackend } from '../crud-api.ts';
import {
	BoolBadgeField,
	ChoiceFilter,
	DynamicField,
	LinkField,
	MultilineField,
	RefListField
} from '../fields.ts';
import { listAll } from '../options.ts';
import { adminItemUrl } from '../paths.ts';
import {
	dateTimeFormatter,
	deleteAction,
	formOptions,
	newAction,
	num,
	redirectToView,
	refChoices,
	rowActions,
	str,
	strings,
	translate,
	volunteeringUrl,
	withCurrentChoice,
	type CrudContext
} from './common.ts';
import { editViewAction, tokenUrl, viewOperation } from './view-actions.ts';

/**
 * Back-office cruds of the volunteer module (docs/VOLUNTEERS.md C.4, COMMANDS.md §12): teams,
 * posts, shifts and volunteers, each filterable by event. The day-to-day work (assignments,
 * attendance, applications) happens on the "Bénévolat" page of an event
 * (`/{locale}/admin/volunteering/{eventId}`). Every delete is checked by the backend
 * (`volunteering.manage` / `volunteer_team.manage`), so the delete button is always offered; the
 * volunteer entities are not batch-deletable (`delete_many` only knows the legacy entities).
 */

/** Events whose volunteering the user can see (`list_volunteering_events`). */
const eventChoices = async () => refChoices(await api_call<Ref[]>('list_volunteering_events'));

/** `"Team (Event)"` choices, optionally of one event. */
async function teamChoices(eventId = ''): Promise<Choice[]> {
	const teams = await listAll<VolunteerTeam>('list_volunteer_teams', eventId ? { eventId } : {});
	return teams.map((team) => ({
		value: team.id,
		label: eventId ? team.name : `${team.name} (${team.event_name})`
	}));
}

/** `"Post — Team (Event)"` choices. */
async function postChoices(): Promise<Choice[]> {
	const posts = await listAll<VolunteerPost>('list_volunteer_posts', { sort: 'team_name' });
	return posts.map((post) => ({
		value: post.id,
		label: `${post.name} — ${post.team_name} (${post.event_name})`
	}));
}

/** Free tags (skills): the typed text is offered as a value. */
function tagsField(name: string, label: string, help?: string): DynamicField {
	const base = new AutocompleteField(name, label, {
		multiple: true,
		allowCreate: true,
		minChars: 1,
		debounceMs: 0,
		help,
		search: async (query: string) => {
			const value = query.trim();
			return value ? [{ value, label: value }] : [];
		}
	});
	return new DynamicField(base, (data) => ({
		initialChoices: strings(data, name).map((value) => ({ value, label: value }))
	}));
}

const statusLabel = (status: unknown) => translate()(`volunteering.status.${String(status)}`);
const statusChoices = (): Choice[] =>
	VOLUNTEER_STATUSES.map((status) => ({ value: status, label: statusLabel(status) }));
const joinList = (value: unknown) => (Array.isArray(value) ? value.join(', ') : '');

function eventFilter() {
	return new ChoiceFilter('event', 'labels.event', {
		placeholder: 'admin.filters.all_events',
		choices: eventChoices
	});
}

function eventField() {
	return new DynamicField(
		new ChoiceField('event_id', 'labels.event', { choices: [], required: true, placeholder: '' }),
		(data) => ({
			choices: withCurrentChoice(eventChoices, str(data, 'event_id'), str(data, 'event_name'))
		})
	);
}

// ---------------------------------------------------------------------------------------------
// Teams (V-02)

export function volunteerTeamPayload(data: Record<string, unknown>): VolunteerTeamPayload {
	return {
		event_id: str(data, 'event_id'),
		name: str(data, 'name'),
		description: str(data, 'description'),
		color: str(data, 'color').trim() || null,
		lead_ids: strings(data, 'lead_ids')
	};
}

/** Team leads picker: same search as the creators (`list_user_options`). */
function leadsField(): DynamicField {
	const base = new AutocompleteField('lead_ids', 'volunteering.fields.leads', {
		multiple: true,
		minChars: 2,
		debounceMs: 250,
		help: 'volunteering.fields.leads_help',
		search: async (query: string) =>
			refChoices(await api_call<Ref[]>('list_user_options', { search: query.trim() }))
	});
	return new DynamicField(base, (data) => ({
		initialChoices: refChoices(Array.isArray(data.leads) ? (data.leads as Ref[]) : [])
	}));
}

export function volunteerTeamsCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<VolunteerTeam> = {
		list: (query, rp) => {
			const eventId = listFilter(rp, 'event');
			return api_call<Paginated<VolunteerTeam>>('list_volunteer_teams', {
				...query,
				...(eventId ? { eventId } : {})
			});
		},
		get: (teamId) => api_call<VolunteerTeam>('get_volunteer_team', { teamId }),
		defaults: (rp) => ({ event_id: str(rp, 'event'), lead_ids: [] }),
		create: (data) =>
			api_call<VolunteerTeam>('create_volunteer_team', { payload: volunteerTeamPayload(data) }),
		update: (teamId, data) =>
			api_call<VolunteerTeam>('update_volunteer_team', {
				teamId,
				payload: volunteerTeamPayload(data)
			}),
		remove: (teamId) => api_call('delete_volunteer_team', { teamId })
	};
	const formatDate = dateTimeFormatter(ctx);
	const formFields = [
		new TextField('name', 'labels.name', { required: true }),
		eventField(),
		new TextareaField('description', 'labels.description', { rows: 4 }),
		new TextField('color', 'volunteering.fields.color', {
			placeholder: '#0d6efd',
			help: 'volunteering.fields.color_help'
		}),
		leadsField()
	];
	const nameOf = (team: VolunteerTeam) => team.name;
	return new CrudDefinition<unknown>({
		name: 'volunteer-teams',
		label: { singular: 'volunteering.team', plural: 'admin.volunteer_team.list_title' },
		operations: [
			new List(
				[
					new TextField('name', 'labels.name', { sortable: true }),
					new LinkField('event_name', 'labels.event', {
						crud: 'events',
						idKey: 'event_id',
						sortable: true,
						hideBelow: 'md'
					}),
					new RefListField('leads', 'volunteering.fields.leads', { crud: null, hideBelow: 'lg' }),
					new TextField('posts_count', 'volunteering.posts', { hideBelow: 'md' })
				],
				rowActions(ctx, 'volunteer-teams', {
					remove: deleteAction<VolunteerTeam>(nameOf, (team) =>
						api_call('delete_volunteer_team', { teamId: team.id })
					)
				}),
				{
					title: 'admin.volunteer_team.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'volunteer-teams')],
					rowLink: new UrlAction(
						'common.view',
						adminItemUrl(ctx.locale, 'volunteer-teams', 'view')
					),
					itemLabel: (item: unknown) => nameOf(item as VolunteerTeam),
					filters: [eventFilter()]
				}
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'volunteer-teams'),
				...formOptions('volunteer_team', true, nameOf)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'volunteer-teams'),
				...formOptions('volunteer_team', false, nameOf)
			}),
			viewOperation<VolunteerTeam>(
				[
					new TextField('name', 'labels.name'),
					new LinkField('event_name', 'labels.event', { crud: 'events', idKey: 'event_id' }),
					new MultilineField('description', 'labels.description'),
					new TextField('color', 'volunteering.fields.color'),
					new RefListField('leads', 'volunteering.fields.leads', { crud: null }),
					new TextField('posts_count', 'volunteering.posts'),
					new TextField('created_at', 'labels.created_at', { formatter: formatDate }),
					new TextField('updated_at', 'labels.updated_at', { formatter: formatDate })
				],
				[
					new UrlAction(
						'volunteering.title',
						volunteeringUrl(ctx, ':event_id'),
						'fas fa-people-group',
						{
							buttonKind: 'outline-secondary',
							appendIdentifier: false
						}
					),
					new UrlAction(
						'volunteering.post',
						tokenUrl(ctx, 'volunteer-posts', 'new', 'team'),
						'fas fa-plus',
						{ buttonKind: 'outline-secondary' }
					),
					editViewAction(ctx, 'volunteer-teams')
				]
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}

// ---------------------------------------------------------------------------------------------
// Posts (V-03)

export function volunteerPostPayload(data: Record<string, unknown>): VolunteerPostPayload {
	return {
		team_id: str(data, 'team_id'),
		name: str(data, 'name'),
		instructions: str(data, 'instructions'),
		required_skills: strings(data, 'required_skills'),
		booth_id: str(data, 'booth_id') || null
	};
}

/** Booths of the venue of the team's event (`list_event_booth_options`). */
function boothChoices(teamId: string, currentId: string, currentLabel: string) {
	return withCurrentChoice(
		async () => {
			if (!teamId) {
				return [];
			}
			const team = await api_call<VolunteerTeam>('get_volunteer_team', { teamId });
			const booths = await api_call<BoothOption[]>('list_event_booth_options', {
				eventId: team.event_id
			});
			return booths.map((booth) => ({ value: booth.id, label: booth.label ?? booth.name }));
		},
		currentId,
		currentLabel
	);
}

export function volunteerPostsCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<VolunteerPost> = {
		list: (query, rp) => {
			const eventId = listFilter(rp, 'event');
			const teamId = listFilter(rp, 'team');
			return api_call<Paginated<VolunteerPost>>('list_volunteer_posts', {
				...query,
				...(eventId ? { eventId } : {}),
				...(teamId ? { teamId } : {})
			});
		},
		get: (postId) => api_call<VolunteerPost>('get_volunteer_post', { postId }),
		defaults: (rp) => ({ team_id: str(rp, 'team'), required_skills: [] }),
		create: (data) =>
			api_call<VolunteerPost>('create_volunteer_post', { payload: volunteerPostPayload(data) }),
		update: (postId, data) =>
			api_call<VolunteerPost>('update_volunteer_post', {
				postId,
				payload: volunteerPostPayload(data)
			}),
		remove: (postId) => api_call('delete_volunteer_post', { postId })
	};
	const formatDate = dateTimeFormatter(ctx);
	const formFields = [
		new TextField('name', 'labels.name', { required: true }),
		new DynamicField(
			new ChoiceField('team_id', 'volunteering.team', {
				choices: [],
				required: true,
				placeholder: ''
			}),
			(data) => ({
				choices: withCurrentChoice(
					() => teamChoices(),
					str(data, 'team_id'),
					str(data, 'team_name')
				)
			})
		),
		new TextareaField('instructions', 'volunteering.fields.instructions', { rows: 4 }),
		tagsField(
			'required_skills',
			'volunteering.fields.required_skills',
			'volunteering.fields.skills_help'
		),
		new DynamicField(
			new ChoiceField('booth_id', 'labels.booth', {
				choices: [],
				placeholder: 'volunteering.fields.no_booth'
			}),
			(data, initial) => {
				const teamId = str(data, 'team_id');
				const own = teamId === str(initial, 'team_id');
				return {
					choices: boothChoices(
						teamId,
						own ? str(initial, 'booth_id') : '',
						own ? str(initial, 'booth_label') : ''
					),
					disabled: !teamId
				};
			},
			{ dependsOn: ['team_id'] }
		)
	];
	const nameOf = (post: VolunteerPost) => post.name;
	return new CrudDefinition<unknown>({
		name: 'volunteer-posts',
		label: { singular: 'volunteering.post', plural: 'admin.volunteer_post.list_title' },
		operations: [
			new List(
				[
					new TextField('name', 'labels.name', { sortable: true }),
					new LinkField('team_name', 'volunteering.team', {
						crud: 'volunteer-teams',
						idKey: 'team_id',
						sortable: true
					}),
					new LinkField('event_name', 'labels.event', {
						crud: 'events',
						idKey: 'event_id',
						hideBelow: 'lg'
					}),
					new TextField('booth_label', 'labels.booth', { hideBelow: 'xl' }),
					new TextField('required_skills', 'volunteering.fields.required_skills', {
						hideBelow: 'lg',
						formatter: joinList
					}),
					new TextField('shifts_count', 'volunteering.shifts', { hideBelow: 'md' })
				],
				rowActions(ctx, 'volunteer-posts', {
					remove: deleteAction<VolunteerPost>(nameOf, (post) =>
						api_call('delete_volunteer_post', { postId: post.id })
					)
				}),
				{
					title: 'admin.volunteer_post.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'volunteer-posts')],
					rowLink: new UrlAction(
						'common.view',
						adminItemUrl(ctx.locale, 'volunteer-posts', 'view')
					),
					itemLabel: (item: unknown) => nameOf(item as VolunteerPost),
					filters: [
						eventFilter(),
						new ChoiceFilter('team', 'volunteering.team', {
							placeholder: 'volunteering.filters.all_teams',
							choices: () => teamChoices()
						})
					]
				}
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'volunteer-posts'),
				...formOptions('volunteer_post', true, nameOf)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'volunteer-posts'),
				...formOptions('volunteer_post', false, nameOf)
			}),
			viewOperation<VolunteerPost>(
				[
					new TextField('name', 'labels.name'),
					new LinkField('team_name', 'volunteering.team', {
						crud: 'volunteer-teams',
						idKey: 'team_id'
					}),
					new LinkField('event_name', 'labels.event', { crud: 'events', idKey: 'event_id' }),
					new MultilineField('instructions', 'volunteering.fields.instructions'),
					new TextField('required_skills', 'volunteering.fields.required_skills', {
						formatter: joinList
					}),
					new TextField('booth_label', 'labels.booth'),
					new TextField('shifts_count', 'volunteering.shifts'),
					new TextField('created_at', 'labels.created_at', { formatter: formatDate }),
					new TextField('updated_at', 'labels.updated_at', { formatter: formatDate })
				],
				[
					new UrlAction(
						'volunteering.shift',
						tokenUrl(ctx, 'volunteer-shifts', 'new', 'post'),
						'fas fa-plus',
						{ buttonKind: 'outline-secondary' }
					),
					editViewAction(ctx, 'volunteer-posts')
				]
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}

// ---------------------------------------------------------------------------------------------
// Shifts (V-04, V-05)

export function volunteerShiftPayload(data: Record<string, unknown>): VolunteerShiftPayload {
	const min = num(data, 'min_volunteers');
	return {
		post_id: str(data, 'post_id'),
		starts_at: fromDateTimeInput(str(data, 'starts_at')),
		ends_at: fromDateTimeInput(str(data, 'ends_at')),
		min_volunteers: min ?? 1,
		max_volunteers: num(data, 'max_volunteers'),
		is_open: data.is_open === true,
		time_slot_id: str(data, 'time_slot_id') || null
	};
}

/** Activity time slots of the post's event (V-05), plus the shift's current one. */
function timeSlotChoices(postId: string, currentId: string, currentLabel: string, locale: string) {
	return withCurrentChoice(
		async () => {
			if (!postId) {
				return [];
			}
			const post = await api_call<VolunteerPost>('get_volunteer_post', { postId });
			const slots = await api_call<TimeSlotOption[]>('list_time_slot_options', {
				eventId: post.event_id
			});
			return slots
				.filter((slot) => slot.event_id === post.event_id)
				.map((slot) => ({
					value: slot.id,
					label: `${formatDateTimeRange(slot.starts_at, slot.ends_at, locale)} · ${slot.booth_label}`
				}));
		},
		currentId,
		currentLabel
	);
}

export function shiftLabel(shift: Pick<VolunteerShift, 'post_name' | 'starts_at'>, locale: string) {
	return `${shift.post_name} · ${formatDateTime(shift.starts_at, locale)}`;
}

export function volunteerShiftsCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<VolunteerShift> = {
		list: (query, rp) => {
			const eventId = listFilter(rp, 'event');
			const teamId = listFilter(rp, 'team');
			return api_call<Paginated<VolunteerShift>>('list_volunteer_shifts', {
				...query,
				...(eventId ? { eventId } : {}),
				...(teamId ? { teamId } : {})
			});
		},
		get: (shiftId) => api_call<VolunteerShift>('get_volunteer_shift', { shiftId }),
		toForm: (shift) => ({
			...shift,
			starts_at: toDateTimeInput(shift.starts_at),
			ends_at: toDateTimeInput(shift.ends_at),
			time_slot_label: shift.time_slot
				? `${formatDateTimeRange(shift.time_slot.starts_at, shift.time_slot.ends_at, ctx.locale)} · ${shift.time_slot.booth_label}`
				: ''
		}),
		defaults: (rp) => ({ post_id: str(rp, 'post'), min_volunteers: 1, is_open: true }),
		create: (data) =>
			api_call<VolunteerShift>('create_volunteer_shift', { payload: volunteerShiftPayload(data) }),
		update: (shiftId, data) =>
			api_call<VolunteerShift>('update_volunteer_shift', {
				shiftId,
				payload: volunteerShiftPayload(data)
			}),
		remove: (shiftId) => api_call('delete_volunteer_shift', { shiftId })
	};
	const formatDate = dateTimeFormatter(ctx);
	const formFields = [
		new DynamicField(
			new ChoiceField('post_id', 'volunteering.post', {
				choices: [],
				required: true,
				placeholder: ''
			}),
			(data) => ({
				choices: withCurrentChoice(postChoices, str(data, 'post_id'), str(data, 'post_name'))
			})
		),
		new DateTimeField('starts_at', 'labels.starts_at', { required: true }),
		new DateTimeField('ends_at', 'labels.ends_at', { required: true }),
		new NumberField('min_volunteers', 'volunteering.fields.min_volunteers', {
			min: 0,
			required: true,
			help: 'volunteering.fields.min_volunteers_help'
		}),
		new NumberField('max_volunteers', 'volunteering.fields.max_volunteers', {
			min: 0,
			help: 'volunteering.fields.max_volunteers_help'
		}),
		new CheckboxField('is_open', 'volunteering.fields.is_open', {
			switch: true,
			help: 'volunteering.fields.is_open_help'
		}),
		new DynamicField(
			new ChoiceField('time_slot_id', 'volunteering.fields.time_slot', {
				choices: [],
				placeholder: 'volunteering.fields.no_time_slot',
				help: 'volunteering.fields.time_slot_help'
			}),
			(data, initial) => {
				const postId = str(data, 'post_id');
				const own = postId === str(initial, 'post_id');
				return {
					choices: timeSlotChoices(
						postId,
						own ? str(initial, 'time_slot_id') : '',
						own ? str(initial, 'time_slot_label') : '',
						ctx.locale
					),
					disabled: !postId
				};
			},
			{ dependsOn: ['post_id'] }
		)
	];
	const nameOf = (shift: VolunteerShift) => shiftLabel(shift, ctx.locale);
	const fill = (_value: unknown, entity: Record<string, unknown>) =>
		`${entity.confirmed_count}/${entity.capacity} · ${translate()(`volunteering.fill.${String(entity.fill_status)}`)}`;
	return new CrudDefinition<unknown>({
		name: 'volunteer-shifts',
		label: { singular: 'volunteering.shift', plural: 'admin.volunteer_shift.list_title' },
		operations: [
			new List(
				[
					new TextField('starts_at', 'labels.starts_at', { sortable: true, formatter: formatDate }),
					new TextField('ends_at', 'labels.ends_at', { formatter: formatDate, hideBelow: 'sm' }),
					new LinkField('post_name', 'volunteering.post', {
						crud: 'volunteer-posts',
						idKey: 'post_id',
						sortable: true
					}),
					new LinkField('team_name', 'volunteering.team', {
						crud: 'volunteer-teams',
						idKey: 'team_id',
						sortable: true,
						hideBelow: 'md'
					}),
					new TextField('fill_status', 'volunteering.fields.fill', { formatter: fill }),
					new BoolBadgeField('is_open', 'volunteering.fields.is_open', { hideBelow: 'lg' })
				],
				rowActions(ctx, 'volunteer-shifts', {
					remove: deleteAction<VolunteerShift>(nameOf, (shift) =>
						api_call('delete_volunteer_shift', { shiftId: shift.id })
					)
				}),
				{
					title: 'admin.volunteer_shift.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'volunteer-shifts')],
					rowLink: new UrlAction(
						'common.view',
						adminItemUrl(ctx.locale, 'volunteer-shifts', 'view')
					),
					itemLabel: (item: unknown) => nameOf(item as VolunteerShift),
					filters: [
						eventFilter(),
						new ChoiceFilter('team', 'volunteering.team', {
							placeholder: 'volunteering.filters.all_teams',
							choices: () => teamChoices()
						})
					]
				}
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'volunteer-shifts'),
				...formOptions('volunteer_shift', true, nameOf)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'volunteer-shifts'),
				...formOptions('volunteer_shift', false, nameOf)
			}),
			viewOperation<VolunteerShift>(
				[
					new LinkField('post_name', 'volunteering.post', {
						crud: 'volunteer-posts',
						idKey: 'post_id'
					}),
					new LinkField('team_name', 'volunteering.team', {
						crud: 'volunteer-teams',
						idKey: 'team_id'
					}),
					new LinkField('event_name', 'labels.event', { crud: 'events', idKey: 'event_id' }),
					new TextField('booth_label', 'labels.booth'),
					new TextField('starts_at', 'labels.starts_at', { formatter: formatDate }),
					new TextField('ends_at', 'labels.ends_at', { formatter: formatDate }),
					new TextField('min_volunteers', 'volunteering.fields.min_volunteers'),
					new TextField('max_volunteers', 'volunteering.fields.max_volunteers'),
					new TextField('fill_status', 'volunteering.fields.fill', { formatter: fill }),
					new TextField('waitlisted_count', 'volunteering.fields.waitlisted'),
					new BoolBadgeField('is_open', 'volunteering.fields.is_open'),
					new TextField('time_slot', 'volunteering.fields.time_slot', {
						formatter: (value) => {
							const slot = value as VolunteerShift['time_slot'];
							return slot
								? `${slot.activity_name ?? translate()('calendar.free_slot')} · ${formatDateTimeRange(slot.starts_at, slot.ends_at, ctx.locale)} · ${slot.booth_label}`
								: '';
						}
					})
				],
				[
					new UrlAction(
						'volunteering.title',
						volunteeringUrl(ctx, ':event_id'),
						'fas fa-people-group',
						{
							buttonKind: 'outline-secondary',
							appendIdentifier: false
						}
					),
					editViewAction(ctx, 'volunteer-shifts')
				],
				nameOf
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}

// ---------------------------------------------------------------------------------------------
// Volunteers (V-07, V-08, V-17)

/**
 * Typed form data → `VolunteerPayload`. The availabilities are given at registration (V-06): the
 * form does not edit them, they are kept from `current` (none on create).
 */
export function volunteerPayload(
	data: Record<string, unknown>,
	current: Volunteer | null
): VolunteerPayload {
	const status = str(data, 'status');
	return {
		event_id: str(data, 'event_id'),
		name: str(data, 'name'),
		email: str(data, 'email').trim() || null,
		phone: str(data, 'phone').trim() || null,
		skills: strings(data, 'skills'),
		team_ids: strings(data, 'team_ids'),
		message: str(data, 'message'),
		notes: str(data, 'notes'),
		...((VOLUNTEER_STATUSES as readonly string[]).includes(status)
			? { status: status as VolunteerStatus }
			: {}),
		availabilities: current?.availabilities ?? []
	};
}

export function availabilitiesText(volunteer: Pick<Volunteer, 'availabilities'>, locale: string) {
	return volunteer.availabilities
		.map((a) => formatDateTimeRange(a.starts_at, a.ends_at, locale))
		.join('\n');
}

export function volunteersCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<Volunteer> = {
		list: (query, rp) => {
			const eventId = listFilter(rp, 'event');
			const status = listFilter(rp, 'status');
			const teamId = listFilter(rp, 'team');
			return api_call<Paginated<Volunteer>>('list_volunteers', {
				...query,
				...(eventId ? { eventId } : {}),
				...(status ? { status } : {}),
				...(teamId ? { teamId } : {})
			});
		},
		get: (volunteerId) => api_call<Volunteer>('get_volunteer', { volunteerId }),
		defaults: (rp) => ({
			event_id: str(rp, 'event'),
			status: 'accepted',
			skills: [],
			team_ids: []
		}),
		create: (data) =>
			api_call<Volunteer>('create_volunteer', { payload: volunteerPayload(data, null) }),
		update: async (volunteerId, data) => {
			const current = await api_call<Volunteer>('get_volunteer', { volunteerId });
			return api_call<Volunteer>('update_volunteer', {
				volunteerId,
				payload: volunteerPayload(data, current)
			});
		},
		remove: (volunteerId) => api_call('delete_volunteer', { volunteerId })
	};
	const formatDate = dateTimeFormatter(ctx);
	const formFields = [
		new TextField('name', 'labels.name', { required: true }),
		eventField(),
		new EmailField('email', 'labels.email'),
		new TextField('phone', 'volunteering.fields.phone'),
		new ChoiceField('status', 'volunteering.fields.status', {
			choices: async () => statusChoices(),
			required: true,
			help: 'volunteering.fields.status_help'
		}),
		new DynamicField(
			new ChoiceField('team_ids', 'volunteering.fields.preferred_teams', {
				choices: [],
				multiple: true,
				expanded: true
			}),
			(data) => {
				const eventId = str(data, 'event_id');
				return { choices: eventId ? () => teamChoices(eventId) : [] };
			},
			{ dependsOn: ['event_id'] }
		),
		tagsField('skills', 'volunteering.fields.skills', 'volunteering.fields.skills_help'),
		new TextareaField('message', 'volunteering.fields.message', { rows: 3 }),
		new TextareaField('notes', 'volunteering.fields.notes', {
			rows: 3,
			help: 'volunteering.fields.notes_help'
		})
	];
	const nameOf = (volunteer: Volunteer) => volunteer.name;
	return new CrudDefinition<unknown>({
		name: 'volunteers',
		label: { singular: 'volunteering.volunteer', plural: 'admin.volunteer.list_title' },
		operations: [
			new List(
				[
					new TextField('name', 'labels.name', { sortable: true }),
					new LinkField('event_name', 'labels.event', {
						crud: 'events',
						idKey: 'event_id',
						hideBelow: 'lg'
					}),
					new TextField('status', 'volunteering.fields.status', {
						sortable: true,
						formatter: statusLabel
					}),
					new TextField('email', 'labels.email', { hideBelow: 'md' }),
					new TextField('phone', 'volunteering.fields.phone', { hideBelow: 'xl' }),
					new RefListField('teams', 'volunteering.fields.preferred_teams', {
						crud: 'volunteer-teams',
						hideBelow: 'lg'
					}),
					new TextField('confirmed_count', 'volunteering.shifts', { hideBelow: 'md' })
				],
				rowActions(ctx, 'volunteers', {
					remove: deleteAction<Volunteer>(nameOf, (volunteer) =>
						api_call('delete_volunteer', { volunteerId: volunteer.id })
					)
				}),
				{
					title: 'admin.volunteer.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'volunteers')],
					rowLink: new UrlAction('common.view', adminItemUrl(ctx.locale, 'volunteers', 'view')),
					itemLabel: (item: unknown) => nameOf(item as Volunteer),
					filters: [
						eventFilter(),
						new ChoiceFilter('status', 'volunteering.fields.status', {
							placeholder: 'volunteering.filters.all_statuses',
							choices: async () => statusChoices()
						}),
						new ChoiceFilter('team', 'volunteering.fields.preferred_teams', {
							placeholder: 'volunteering.filters.all_teams',
							choices: () => teamChoices()
						})
					]
				}
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'volunteers'),
				...formOptions('volunteer', true, nameOf)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'volunteers'),
				...formOptions('volunteer', false, nameOf)
			}),
			viewOperation<Volunteer>(
				[
					new TextField('name', 'labels.name'),
					new LinkField('event_name', 'labels.event', { crud: 'events', idKey: 'event_id' }),
					new TextField('status', 'volunteering.fields.status', { formatter: statusLabel }),
					new TextField('username', 'volunteering.fields.account'),
					new TextField('email', 'labels.email'),
					new TextField('phone', 'volunteering.fields.phone'),
					new RefListField('teams', 'volunteering.fields.preferred_teams', {
						crud: 'volunteer-teams'
					}),
					new TextField('skills', 'volunteering.fields.skills', { formatter: joinList }),
					new MultilineField('availabilities', 'volunteering.fields.availabilities', {
						formatter: (_value, entity) =>
							availabilitiesText(entity as unknown as Volunteer, ctx.locale) ||
							translate()('volunteering.always_available')
					}),
					new MultilineField('message', 'volunteering.fields.message'),
					new MultilineField('notes', 'volunteering.fields.notes'),
					new TextField('confirmed_count', 'volunteering.shifts'),
					new TextField('waitlisted_count', 'volunteering.fields.waitlisted'),
					new TextField('planned_minutes', 'volunteering.fields.planned_hours', {
						formatter: (value) => formatMinutes(Number(value))
					}),
					new TextField('worked_minutes', 'volunteering.fields.worked_hours', {
						formatter: (value) => formatMinutes(Number(value))
					}),
					new TextField('created_at', 'labels.created_at', { formatter: formatDate })
				],
				[
					new UrlAction(
						'volunteering.title',
						volunteeringUrl(ctx, ':event_id'),
						'fas fa-people-group',
						{
							buttonKind: 'outline-secondary',
							appendIdentifier: false
						}
					),
					editViewAction(ctx, 'volunteers')
				]
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}
