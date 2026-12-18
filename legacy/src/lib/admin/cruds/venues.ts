import {
	CallbackAction,
	Columns,
	CrudDefinition,
	EmailField,
	Edit,
	ImageField,
	List,
	New,
	TextField,
	UrlAction,
	type UploadedImage
} from '@orbitale/svelte-admin';
import { goto } from '$app/navigation';
import { api_call } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { errorMessage } from '#lib/errors.ts';
import { toast } from '#lib/toast.svelte.ts';
import type {
	LayoutSaveResult,
	NestedFloorPayload,
	Paginated,
	Venue,
	VenueListItem,
	VenuePayload
} from '#lib/types.ts';
import { createProcessor, createProvider, type CrudBackend } from '../crud-api.ts';
import { LayoutField, RefListField } from '../fields.ts';
import { loadVenueLayout, type FloorNode } from '../layout.ts';
import { adminItemUrl, adminUrl } from '../paths.ts';
import {
	batchDeleteAction,
	creatorsField,
	dateTimeFormatter,
	deleteAction,
	newAction,
	nullableStr,
	flashKept,
	redirectToView,
	formOptions,
	rowActions,
	str,
	strings,
	translate,
	type CrudContext
} from './common.ts';
import { editViewAction, viewOperation } from './view-actions.ts';

/** A venue with its layout tree in `floors` (view and edit pages, ADM-004). */
export type VenueWithLayout = Omit<Venue, 'floors'> & { floors: FloorNode[] };

const MAP_MAX_BYTES = 5 * 1024 * 1024;

/** Venue address on one line (ADM-004 index/detail). */
export function venueAddress(venue: Partial<Venue>): string {
	return [venue.address1, venue.address2, venue.zip_code, venue.city, venue.state, venue.country]
		.filter((part): part is string => typeof part === 'string' && part.trim() !== '')
		.join(', ');
}

/**
 * Typed form data → `VenuePayload`. The (large) map is only sent when it changed, the nested
 * layout only when edited (`floors` absent), the creators on the web target only.
 */
export function venuePayload(
	data: Record<string, unknown>,
	current: Venue | null,
	withCreators: boolean
): VenuePayload {
	const payload: VenuePayload = {
		name: str(data, 'name'),
		address1: nullableStr(data, 'address1'),
		address2: nullableStr(data, 'address2'),
		state: nullableStr(data, 'state'),
		zip_code: nullableStr(data, 'zip_code'),
		city: nullableStr(data, 'city'),
		country: nullableStr(data, 'country'),
		latitude: nullableStr(data, 'latitude'),
		longitude: nullableStr(data, 'longitude'),
		contact_name: nullableStr(data, 'contact_name'),
		contact_email: nullableStr(data, 'contact_email'),
		contact_phone: nullableStr(data, 'contact_phone')
	};
	const map = data.map_image;
	if (map && typeof map === 'object') {
		const image = map as UploadedImage;
		Object.assign(payload, {
			map_image: image.dataUrl,
			map_width: image.width,
			map_height: image.height
		});
	} else if (map === null && (current?.map_image ?? null) !== null) {
		Object.assign(payload, { map_image: null, map_width: null, map_height: null });
	}
	if (Array.isArray(data.floors)) {
		payload.floors = data.floors as NestedFloorPayload[];
	}
	if (withCreators) {
		payload.creator_ids = strings(data, 'creator_ids');
	}
	return payload;
}

async function getWithLayout(venueId: string): Promise<VenueWithLayout> {
	const [venue, floors] = await Promise.all([
		api_call<Venue>('get_venue', { venueId }),
		loadVenueLayout(venueId)
	]);
	return { ...venue, floors };
}

/** ADM-005 / BR-038: deep copy (confirmation), then edit the copy. */
function copyAction(ctx: CrudContext): CallbackAction {
	return new CallbackAction(
		'labels.copy',
		'fas fa-copy',
		async (item?: unknown) => {
			const venue = item as VenueWithLayout;
			if (!(await confirm(translate()('venue.copy.confirm'), { variant: 'primary' }))) {
				return;
			}
			try {
				const name = `${venue.name}${translate()('venue.copy.suffix')}`;
				const created = await api_call<Venue>('copy_venue', { venueId: venue.id, name });
				toast(translate()('crud.created', { name: created.name }));
				await goto(adminUrl(ctx.locale, 'venues', 'edit', { id: created.id }));
			} catch (error) {
				toast(errorMessage(error, translate()), 'danger');
			}
		},
		{ buttonKind: 'outline-secondary', refresh: false }
	);
}

export function venuesCrud(ctx: CrudContext): CrudDefinition<unknown> {
	const backend: CrudBackend<VenueWithLayout | VenueListItem> = {
		list: (query) => api_call<Paginated<VenueListItem>>('list_venues', { ...query }),
		get: getWithLayout,
		create: async (data) => {
			const saved = await api_call<LayoutSaveResult<Venue>>('create_venue', {
				payload: venuePayload(data, null, ctx.isWeb)
			});
			flashKept(saved);
			return { ...saved, floors: [] };
		},
		update: async (venueId, data) => {
			const current = await api_call<Venue>('get_venue', { venueId });
			const saved = await api_call<LayoutSaveResult<Venue>>('update_venue', {
				venueId,
				payload: venuePayload(data, current, ctx.isWeb)
			});
			flashKept(saved);
			return { ...saved, floors: [] };
		},
		remove: (venueId) => api_call('delete_venue', { venueId })
	};

	const formatDate = dateTimeFormatter(ctx);
	const map = new ImageField('map_image', 'labels.map_or_plan', {
		maxBytes: MAP_MAX_BYTES,
		removable: true,
		previewMaxHeight: 800,
		help: 'admin.venue.map_help'
	});
	const formFields = [
		new Columns('venue', '', [
			{
				name: 'general',
				label: 'admin.venue.sections.general',
				size: 6,
				fields: [
					new TextField('name', 'labels.name', { required: true }),
					...(ctx.isWeb ? [creatorsField()] : []),
					new TextField('address1', 'labels.address1', {
						attributes: { autocomplete: 'address-line1' }
					}),
					new TextField('address2', 'labels.address2', {
						attributes: { autocomplete: 'address-line2' }
					}),
					new TextField('zip_code', 'labels.zip_code', {
						attributes: { autocomplete: 'postal-code' }
					}),
					new TextField('city', 'labels.city', { attributes: { autocomplete: 'address-level2' } }),
					new TextField('state', 'labels.state', {
						attributes: { autocomplete: 'address-level1' }
					}),
					new TextField('country', 'labels.country', {
						attributes: { autocomplete: 'country-name' }
					}),
					new TextField('latitude', 'labels.latitude'),
					new TextField('longitude', 'labels.longitude')
				]
			},
			{
				name: 'contact',
				label: 'admin.venue.sections.contact',
				size: 6,
				fields: [
					new TextField('contact_name', 'admin.venue.contact_name'),
					new EmailField('contact_email', 'admin.venue.contact_email'),
					new TextField('contact_phone', 'admin.venue.contact_phone', {
						attributes: { type: 'tel', autocomplete: 'tel' }
					}),
					map
				]
			}
		]),
		new LayoutField('floors', 'labels.floors', { help: 'admin.layout.help' })
	];

	const remove = ctx.isAdmin
		? deleteAction<VenueListItem>(
				(venue) => venue.name,
				(venue) => api_call('delete_venue', { venueId: venue.id })
			)
		: null;

	return new CrudDefinition<unknown>({
		name: 'venues',
		label: { singular: 'labels.venue', plural: 'admin.venue.list_title' },
		operations: [
			new List(
				[
					new TextField('name', 'labels.name', { sortable: true }),
					new TextField('city', 'labels.city', { sortable: true, hideBelow: 'md' }),
					new TextField('address1', 'labels.address', {
						hideBelow: 'lg',
						formatter: (_value, entity) => venueAddress(entity as Partial<Venue>)
					}),
					new TextField('floors_count', 'admin.venue.floors_count'),
					new TextField('has_map', 'labels.map_or_plan', {
						hideBelow: 'lg',
						formatter: (value) => (value ? translate()('common.yes') : translate()('common.no'))
					}),
					new TextField('created_at', 'labels.created_at', {
						hideBelow: 'lg',
						sortable: true,
						formatter: formatDate
					})
				],
				rowActions(ctx, 'venues', { remove }),
				{
					// The list heading is the section name, as in the earlier admin.
					title: 'admin.venue.list_title',
					search: { placeholder: 'crud.search_placeholder' },
					emptyMessage: 'crud.no_results',
					pagination: { enabled: true, itemsPerPage: 20 },
					globalActions: [newAction(ctx, 'venues')],
					batchActions: ctx.isAdmin
						? [batchDeleteAction<VenueListItem>('venue', (venue) => venue.name)]
						: [],
					rowLink: new UrlAction('common.view', adminItemUrl(ctx.locale, 'venues', 'view')),
					itemLabel: (item: unknown) => (item as VenueListItem).name
				}
			),
			new New(formFields, [], {
				redirectTo: redirectToView(ctx, 'venues'),
				...formOptions('venue', true, (saved: Venue) => saved.name)
			}),
			new Edit(formFields, [], {
				redirectTo: redirectToView(ctx, 'venues'),
				...formOptions('venue', false, (saved: Venue) => saved.name)
			}),
			viewOperation<VenueWithLayout>(
				[
					new TextField('name', 'labels.name'),
					new TextField('address1', 'labels.address', {
						formatter: (_value, entity) => venueAddress(entity as Partial<Venue>)
					}),
					new TextField('latitude', 'labels.latitude'),
					new TextField('longitude', 'labels.longitude'),
					new TextField('contact_name', 'admin.venue.contact_name'),
					new TextField('contact_email', 'admin.venue.contact_email'),
					new TextField('contact_phone', 'admin.venue.contact_phone'),
					...(ctx.isWeb ? [new RefListField('creators', 'labels.creators', { crud: null })] : []),
					new TextField('created_at', 'labels.created_at', { formatter: formatDate }),
					new TextField('updated_at', 'labels.updated_at', { formatter: formatDate }),
					new TextField('map_width', 'admin.venue.map_size', {
						formatter: (_value, entity) =>
							entity.map_width ? `${entity.map_width} × ${entity.map_height} px` : ''
					}),
					map,
					new LayoutField('floors', 'labels.floors')
				],
				[copyAction(ctx), editViewAction(ctx, 'venues')]
			)
		],
		stateProvider: createProvider(backend),
		stateProcessor: createProcessor(backend)
	});
}
