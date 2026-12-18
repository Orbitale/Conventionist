import { carriedFormValues, formPageKey } from './carry-over.ts';
import {
	CallbackStateProcessor,
	CallbackStateProvider,
	ForbiddenError,
	NotFoundError,
	PaginatedResults,
	ValidationError,
	type CrudOperation,
	type RequestParameters
} from '@orbitale/svelte-admin';
import { ApiError } from '#lib/api.ts';
import type { Paginated, SortDirection } from '#lib/types.ts';

/**
 * Glue between SvelteAdmin's state providers/processors and the Conventionist command layer
 * (`api_call`, all three targets): list queries built from the request parameters (URL state of
 * the List operation, docs/SVELTEADMIN.md §2.5), errors mapped to SvelteAdmin errors (§4).
 */

/** Items per page of every list (EasyAdmin default, ADM-023). */
export const PER_PAGE = 20;

/** Parameters of the `list_*` commands. */
export interface ListQuery {
	page: number;
	perPage: number;
	sort?: string;
	direction?: SortDirection;
	search: string;
}

function firstString(value: unknown): string {
	if (Array.isArray(value)) {
		return firstString(value[0]);
	}
	return typeof value === 'string' ? value : typeof value === 'number' ? String(value) : '';
}

/**
 * `list_*` parameters from the List request parameters: `page`, `sort[<field>]=ASC|DESC` (first
 * one wins), `search`. Bogus values fall back to the defaults (the command clamps the page).
 */
export function listQuery(
	requestParameters: RequestParameters,
	perPage = PER_PAGE,
	sortable: ReadonlySet<string> | null = null
): ListQuery {
	const page = Number.parseInt(firstString(requestParameters.page), 10);
	const query: ListQuery = {
		page: Number.isFinite(page) && page > 0 ? page : 1,
		perPage,
		search: firstString(requestParameters.search).trim()
	};
	const sort = requestParameters.sort;
	if (sort && typeof sort === 'object') {
		for (const [field, direction] of Object.entries(sort)) {
			const normalized = String(direction).toUpperCase();
			// SA-04 / Q-15: only the sortable columns of the list (a bogus link is ignored).
			if (
				/^[a-z_]+$/.test(field) &&
				(!sortable || sortable.has(field)) &&
				(normalized === 'ASC' || normalized === 'DESC')
			) {
				query.sort = field;
				query.direction = normalized === 'ASC' ? 'asc' : 'desc';
				break;
			}
		}
	}
	return query;
}

/** A list filter value (`filters[<name>]=…`), `''` when absent. */
export function listFilter(requestParameters: RequestParameters, name: string): string {
	const filters = requestParameters.filters;
	return filters && typeof filters === 'object'
		? firstString((filters as Record<string, unknown>)[name]).trim()
		: '';
}

/** A `list_*` result as SvelteAdmin paginated results. */
export function toPaginatedResults<T>(result: Paginated<T>): PaginatedResults<T> {
	const pages = Math.max(1, Math.ceil(result.total / Math.max(1, result.per_page)));
	return new PaginatedResults(result.page, pages, result.total, result.items);
}

/**
 * Command errors as SvelteAdmin expects them: `validation_failed` → `ValidationError` (the form
 * keeps the typed values and shows each violation under its field), anything else unchanged (the
 * operation shows a generic error; `ApiError.message` is an i18n key).
 */
export function toAdminError(
	error: unknown,
	mapViolation: (violation: AdminViolation) => AdminViolation = defaultViolationMapping
): unknown {
	if (error instanceof ApiError && error.code === 'validation_failed') {
		return new ValidationError(
			error.violations
				// BR-008/BR-009 companion violations have an empty message: nothing to show.
				.filter((violation) => violation.message.trim() !== '')
				.map((violation) =>
					mapViolation({
						field: violation.field || null,
						message: violation.message,
						params: violation.params
					})
				),
			error.message
		);
	}
	return error;
}

/** A violation as SvelteAdmin displays it. */
export type AdminViolation = {
	field: string | null;
	message: string;
	params?: Record<string, unknown>;
};

/**
 * Violations of the nested layout (`floors.0.rooms.1.name`, `rooms.…`, `booths.…`) belong to the
 * layout field (`floors`/`rooms`/`booths`), which shows them under each nested input
 * (`params.path`). A `payload.` prefix is dropped.
 */
export function defaultViolationMapping(violation: AdminViolation): AdminViolation {
	const field = violation.field?.replace(/^payload\./, '') ?? null;
	const nested = field ? /^(floors|rooms|booths)\./.exec(field) : null;
	if (field && nested) {
		return { ...violation, field: nested[1], params: { ...violation.params, path: field } };
	}
	return { ...violation, field };
}

/** `true` for the `not_found` command error. */
export function isNotFound(error: unknown): boolean {
	return error instanceof ApiError && error.code === 'not_found';
}

/** Operation names used by the back-office cruds. */
export type OperationName = 'list' | 'new' | 'edit' | 'view' | 'delete' | string;

/** How a crud reads and writes its entities through the command layer. */
export interface CrudBackend<T, F extends Record<string, unknown> = Record<string, unknown>> {
	/** `list_*` call. */
	list: (query: ListQuery, requestParameters: RequestParameters) => Promise<Paginated<T>>;
	/** `get_*` call. */
	get: (id: string) => Promise<T>;
	/** Entity → form values of the Edit operation (default: the entity itself). */
	toForm?: (entity: T) => F | Promise<F>;
	/** Initial values of the New operation (may read the query string, e.g. `?event=`). */
	defaults?: (requestParameters: RequestParameters) => F | Promise<F>;
	/** `create_*` call with the typed form data. */
	create?: (data: F, requestParameters: RequestParameters) => Promise<T>;
	/** `update_*` call with the typed form data. */
	update?: (id: string, data: F, requestParameters: RequestParameters) => Promise<T>;
	/** `delete_*` call. */
	remove?: (id: string) => Promise<unknown>;
	/** Runs after a successful create/update (e.g. warnings about kept layout items, Q-13). */
	afterSave?: (saved: T, operation: OperationName) => void;
	/** Moves violations to the field that displays them (default: `defaultViolationMapping`). */
	mapViolation?: (violation: AdminViolation) => AdminViolation;
	perPage?: number;
}

function requireId(requestParameters: RequestParameters): string {
	const id = firstString(requestParameters.id);
	if (!id) {
		throw new ApiError('not_found', 'errors.not_found', 404);
	}
	return id;
}

/**
 * State provider of a crud: lists, entities (view/edit/delete; `null` = not found, displayed by
 * the theme), defaults (new). Custom operations receive the entity when the URL has an `id`.
 */
export function createProvider<T, F extends Record<string, unknown>>(backend: CrudBackend<T, F>) {
	return new CallbackStateProvider<T>(
		async (operation: CrudOperation, requestParameters: RequestParameters) => {
			if (operation.name === 'list') {
				const query = listQuery(requestParameters, backend.perPage, sortableFields(operation));
				return toPaginatedResults(await backend.list(query, requestParameters));
			}
			const carried = carriedFormValues(
				formPageKey(crudNameOf(operation), operation.name, requestParameters.id)
			);
			const withCarried = (data: unknown) =>
				(carried
					? { ...(data as Record<string, unknown>), ...carried, __carried: Object.keys(carried) }
					: data) as T;
			if (operation.name === 'new') {
				return withCarried((await backend.defaults?.(requestParameters)) ?? {});
			}
			try {
				const entity = await backend.get(requireId(requestParameters));
				if (operation.name === 'edit' && backend.toForm) {
					return withCarried(await backend.toForm(entity));
				}
				return operation.name === 'edit' ? withCarried(entity) : entity;
			} catch (error) {
				// SA-03: SvelteAdmin's typed errors, shown as translated "not found" / "forbidden"
				// messages (`loadEntity()`), never the raw message of the command.
				if (isNotFound(error)) {
					throw new NotFoundError();
				}
				if (error instanceof ApiError && error.code === 'forbidden') {
					throw new ForbiddenError();
				}
				throw error;
			}
		}
	);
}

/** Names of the sortable columns of a List operation. */
export function sortableFields(operation: CrudOperation): Set<string> {
	return new Set(
		operation.fields
			.filter((field) => !!(field.options as { sortable?: boolean } | undefined)?.sortable)
			.map((field) => field.name)
	);
}

function crudNameOf(operation: CrudOperation): string {
	try {
		return operation.crud.name;
	} catch {
		return '';
	}
}

/** State processor of a crud: create (new), update (edit), delete; resolves to the saved entity. */
export function createProcessor<T, F extends Record<string, unknown>>(backend: CrudBackend<T, F>) {
	return new CallbackStateProcessor<T>(
		async (data: unknown, operation: CrudOperation, requestParameters: RequestParameters) => {
			try {
				if (operation.name === 'new' && backend.create) {
					const saved = await backend.create(data as F, requestParameters);
					backend.afterSave?.(saved, operation.name);
					return saved;
				}
				if (operation.name === 'edit' && backend.update) {
					const saved = await backend.update(
						requireId(requestParameters),
						data as F,
						requestParameters
					);
					backend.afterSave?.(saved, operation.name);
					return saved;
				}
				if (operation.name === 'delete' && backend.remove) {
					return await backend.remove(requireId(requestParameters));
				}
			} catch (error) {
				throw toAdminError(error, (violation) =>
					(backend.mapViolation ?? ((v) => v))(defaultViolationMapping(violation))
				);
			}
			throw new Error(`Operation "${operation.name}" is not supported by this crud.`);
		}
	);
}
