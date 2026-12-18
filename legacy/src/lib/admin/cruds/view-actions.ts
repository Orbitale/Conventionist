import {
	UrlAction,
	View,
	type Action,
	type FieldInterface,
	type FieldOptions
} from '@orbitale/svelte-admin';
import { adminItemUrl, adminUrl, type AdminCrud } from '../paths.ts';
import type { CrudContext } from './common.ts';

/**
 * The View operation of a back-office crud: SvelteAdmin's `View`, titled with the entity's name
 * and with the page actions of the earlier admin (run with the entity; `UrlAction`s replace the
 * `:field` tokens of their URL, item URLs end with `/:id`; `visible(item)` hides the
 * actions that do not apply).
 */
export function viewOperation<T>(
	fields: FieldInterface<FieldOptions>[],
	actions: Action[],
	title: (entity: T) => string = (entity) =>
		String((entity as { name?: unknown } | null)?.name ?? '')
): View {
	return new View(fields, {
		actions,
		title: (item: unknown) => (item ? title(item as T) : '')
	});
}

/** "Edit" button of a view page (`…/edit/<id>`). */
export function editViewAction(ctx: CrudContext, crud: AdminCrud): Action {
	return new UrlAction('common.edit', adminItemUrl(ctx.locale, crud, 'edit'), 'fas fa-pen', {
		buttonKind: 'primary'
	});
}

/**
 * URL of `adminUrl(crud, operation)` with `param=:token` in the query string: the token is
 * replaced with the entity's field by `UrlAction.url(item)` (`URLSearchParams` would encode it).
 */
export function tokenUrl(
	ctx: CrudContext,
	crud: AdminCrud,
	operation: string,
	param: string,
	token = ':id'
): string {
	return `${adminUrl(ctx.locale, crud, operation)}?${param}=${token}`;
}
