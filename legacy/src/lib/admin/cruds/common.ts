import {
	AutocompleteField,
	CallbackAction,
	KeyValueObjectField,
	UrlAction,
	type Action,
	type Choice,
	type FieldFormatter,
	type ObjectOptions,
	type ViewFieldTheme
} from '@orbitale/svelte-admin';
import { get } from 'svelte/store';
import { api_call, ApiError } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { errorMessage } from '#lib/errors.ts';
import { pluralTranslator, t } from '#lib/i18n/index.ts';
import { toast } from '#lib/toast.svelte.ts';
import type {
	DeletableEntity,
	DeleteBlocker,
	DeleteManyResult,
	KeptLayoutItem,
	Ref
} from '#lib/types.ts';
import { formatDateTime } from '#lib/utils/format.ts';
import { blockersReason, keptItemsLines } from '../blockers.ts';
import { DynamicField } from '../fields.ts';
import { adminPath, adminItemUrl, adminUrl, type AdminCrud } from '../paths.ts';
import { listedNames } from './names.ts';

/** What the crud factories need to know about the page (docs/SVELTEADMIN.md §4). */
export interface CrudContext {
	locale: string;
	/** `ROLE_ADMIN` (local targets: always, the built-in local administrator). */
	isAdmin: boolean;
	/** Web target: creators fields and the Users crud exist (D-4). */
	isWeb: boolean;
}

export const translate = () => get(t);
export const translatePlural = () => pluralTranslator(get(t));

/** Date-time cells (Q-36: one format everywhere). */
export function dateTimeFormatter(ctx: CrudContext): FieldFormatter {
	return (value) => formatDateTime(typeof value === 'string' ? value : null, ctx.locale);
}

/** `Ref[]` → autocomplete/choice options. */
export function refChoices(refs: { id: string; name: string; label?: string }[]): Choice[] {
	return refs.map((ref) => ({ value: ref.id, label: ref.label ?? ref.name }));
}

/**
 * Choices of a select whose current value may not be offered to the user (e.g. an event's venue
 * owned by someone else): the current value is kept first, with its label from the entity.
 */
export function withCurrentChoice(
	load: () => Promise<Choice[]>,
	current: string | null | undefined,
	currentLabel: string | null | undefined
): () => Promise<Choice[]> {
	return async () => {
		const choices = await load().catch(() => [] as Choice[]);
		return current && !choices.some((choice) => choice.value === current)
			? [{ value: current, label: currentLabel ?? current }, ...choices]
			: choices;
	};
}

/**
 * Creators picker (BR-023/BR-024, Q-22, D-3/OQ-004): `list_user_options({ search })` gives
 * suggestions to admins and only the exact username/e-mail match to other users. The labels of
 * the current creators come from the entity's `creators`.
 */
export function creatorsField(): DynamicField {
	const base = new AutocompleteField('creator_ids', 'labels.creators', {
		multiple: true,
		minChars: 2,
		debounceMs: 250,
		help: 'admin.field.creators.help',
		search: async (query: string) =>
			refChoices(await api_call<Ref[]>('list_user_options', { search: query.trim() }))
	});
	return new DynamicField(base, (data) => ({
		initialChoices: refChoices(Array.isArray(data.creators) ? (data.creators as Ref[]) : [])
	}));
}

/** Equipment editor (ADM-022, BR-037): name → quantity rows, displayed as `name = quantity`. */
export class EquipmentField extends KeyValueObjectField {
	readonly viewComponent: ViewFieldTheme = 'cv_equipment';

	constructor(name: string, label: string, options: Partial<ObjectOptions> = {}) {
		super(name, label, '', {
			valueType: 'number',
			keyLabel: 'equipment.name',
			valueLabel: 'equipment.quantity',
			addLabel: 'equipment.add',
			...options
		} as ObjectOptions);
	}
}

/** Row actions shared by every crud: view, edit (when allowed), then `extra`, then delete. */
export function rowActions(
	ctx: CrudContext,
	crud: AdminCrud,
	options: { edit?: boolean; extra?: Action[]; remove?: Action | null } = {}
): Action[] {
	const actions: Action[] = [
		new UrlAction('common.view', adminItemUrl(ctx.locale, crud, 'view'), 'fas fa-eye', {
			buttonKind: 'outline-secondary'
		})
	];
	if (options.edit !== false) {
		actions.push(
			new UrlAction('common.edit', adminItemUrl(ctx.locale, crud, 'edit'), 'fas fa-pen', {
				buttonKind: 'outline-secondary'
			})
		);
	}
	actions.push(...(options.extra ?? []));
	if (options.remove) {
		actions.push(options.remove);
	}
	return actions;
}

/** "Add new" button of a list. */
export function newAction(ctx: CrudContext, crud: AdminCrud): Action {
	return new UrlAction('crud.new', adminUrl(ctx.locale, crud, 'new'), 'fas fa-plus', {
		buttonKind: 'primary'
	});
}

/** Message of a failed delete, with what still uses the item (Q-23). */
export function deleteErrorMessage(error: unknown): string {
	const blocking = (error as { blocking?: DeleteBlocker[] } | null)?.blocking;
	const reason = blockersReason(blocking, translate(), translatePlural());
	const message = errorMessage(error, translate());
	return reason ? `${message} ${reason}` : message;
}

/**
 * Row delete (admins only, legacy `CAN_DELETE_*`): confirmation naming the item, BR-049 flash,
 * `conflict` explained (Q-23). The list refetches afterwards.
 */
export function deleteAction<T extends { id: string }>(
	nameOf: (item: T) => string,
	remove: (item: T) => Promise<unknown>
): Action {
	return new CallbackAction(
		'common.delete',
		'fas fa-trash',
		async (item?: unknown) => {
			const entity = item as T;
			const name = nameOf(entity);
			if (!(await confirm(translate()('crud.delete_confirm', { name })))) {
				return;
			}
			try {
				await remove(entity);
				toast(translate()('crud.deleted', { name }));
			} catch (error) {
				toast(deleteErrorMessage(error), 'danger');
			}
		},
		{ buttonKind: 'outline-danger' }
	);
}

/**
 * Batch delete (ADM-023, SPEC D-5): one confirmation naming the selected items (N-03), then
 * `delete_many`; deleted and refused items are reported (Q-23).
 */
export function batchDeleteAction<T extends { id: string }>(
	entity: DeletableEntity,
	nameOf: (item: T) => string
): Action {
	return new CallbackAction(
		'crud.batch_delete',
		'fas fa-trash',
		async (items?: unknown) => {
			const selected = (Array.isArray(items) ? items : []) as T[];
			if (selected.length === 0) {
				return;
			}
			const names = new Map(selected.map((item) => [item.id, nameOf(item)]));
			const ids = selected.map((item) => item.id);
			const tn = translatePlural();
			const confirmed = await confirm(tn('crud.batch_delete_confirm', ids.length), {
				details: listedNames(
					ids,
					(id) => names.get(id) ?? id,
					(count) => tn('crud.batch_delete_more', count)
				)
			});
			if (!confirmed) {
				return;
			}
			try {
				const result = await api_call<DeleteManyResult>('delete_many', { entity, ids });
				if (result.deleted.length > 0) {
					toast(tn('crud.batch_deleted', result.deleted.length));
				}
				for (const refusal of result.refused) {
					toast(
						translate()('crud.batch_refused', {
							name: names.get(refusal.id) ?? refusal.id,
							reason:
								blockersReason(refusal.blocking, translate(), tn) ?? translate()(refusal.message)
						}),
						'danger'
					);
				}
			} catch (error) {
				toast(errorMessage(error, translate()), 'danger');
			}
		},
		{ buttonKind: 'outline-danger' }
	);
}

/**
 * BR-049 message after a create/update, naming the saved entity: the `successMessage` of the New
 * and Edit operations (SvelteAdmin notifies it, then redirects).
 */
/**
 * Options of the New/Edit operations (REVIEW-SVELTEADMIN SA-09/SA-10): the success notification
 * (`savedMessage`), a specific heading (`admin.<entity>.new_title`, `admin.<entity>.edit_heading`), a "Create" / "Save" button and `novalidate` (the translated violations
 * of the backend are shown instead of the browser's own bubbles, Q-21).
 */
export function formOptions<T>(entity: string, created: boolean, nameOf: (item: T) => string) {
	return {
		successMessage: savedMessage(created, nameOf),
		title: `admin.${entity}.${created ? 'new_title' : 'edit_heading'}`,
		submitLabel: created ? 'common.create' : 'common.save',
		novalidate: true
	};
}

export function savedMessage<T>(
	created: boolean,
	nameOf: (saved: T) => string
): (result: unknown) => null {
	// Toasted here, already translated (SA-16): SvelteAdmin gets `null` (no notification of its own).
	return (result) => {
		toast(
			translate()(created ? 'crud.created' : 'crud.updated', { name: nameOf(result as T) }),
			'success'
		);
		return null;
	};
}

/** After a nested layout save: the removed items the backend kept, and why (Q-13). */
export function flashKept(saved: unknown): void {
	const kept = (saved as { kept?: KeptLayoutItem[] } | null)?.kept ?? [];
	if (kept.length > 0) {
		const tn = translatePlural();
		toast(
			[tn('admin.layout.kept', kept.length), ...keptItemsLines(kept, tn).map((l) => `• ${l}`)].join(
				'\n'
			),
			'warning'
		);
	}
}

/** After saving: the view page of the saved entity (as the earlier admin did). */
export function redirectToView(ctx: CrudContext, crud: AdminCrud) {
	return (result: unknown) => {
		const id = (result as { id?: unknown } | null)?.id;
		return typeof id === 'string'
			? adminUrl(ctx.locale, crud, 'view', { id })
			: adminUrl(ctx.locale, crud);
	};
}

/** Calendar of an event (`/{locale}/admin/calendar/{id}`, ADM-016). */
export function calendarUrl(ctx: CrudContext, eventId?: string): string {
	return adminPath(ctx.locale, eventId ? `/calendar/${eventId}` : '/calendar');
}

/** "Bénévolat" page of an event (docs/VOLUNTEERS.md C.4), or the event picker. */
export function volunteeringUrl(ctx: CrudContext, eventId?: string): string {
	return adminPath(ctx.locale, eventId ? `/volunteering/${eventId}` : '/volunteering');
}

/** A string from typed form data (`''` when absent). */
export function str(data: Record<string, unknown>, key: string): string {
	const value = data[key];
	return typeof value === 'string'
		? value
		: value === null || value === undefined
			? ''
			: String(value);
}

/** A nullable string (`null` when empty), for optional text columns. */
export function nullableStr(data: Record<string, unknown>, key: string): string | null {
	const value = str(data, key).trim();
	return value === '' ? null : value;
}

/** A nullable number from typed data. */
export function num(data: Record<string, unknown>, key: string): number | null {
	const value = data[key];
	if (value === null || value === undefined || value === '') {
		return null;
	}
	const parsed = typeof value === 'number' ? value : Number(value);
	return Number.isFinite(parsed) ? parsed : null;
}

/** A string list from typed data (multiple choice/autocomplete). */
export function strings(data: Record<string, unknown>, key: string): string[] {
	const value = data[key];
	return Array.isArray(value) ? value.map(String).filter((v) => v !== '') : [];
}

/** Thrown by providers when the user may not see a page (shown by the error page). */
export function forbidden(): ApiError {
	return new ApiError('forbidden', 'errors.forbidden', 403);
}
