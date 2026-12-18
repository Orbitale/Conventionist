import type { SortDirection } from '#lib/types.ts';
import type { Args } from './args.ts';

export const DEFAULT_PER_PAGE = 20;
export const MAX_PER_PAGE = 100;

export interface ListQuery<S extends string> {
	page: number;
	perPage: number;
	sort: S;
	direction: SortDirection;
	search: string;
}

/**
 * Reads the common parameters of `list_*` commands (`ListParams` in `#lib/types.ts`):
 * `page` ≥ 1, `perPage` in 1..100, `sort` in the whitelist (never interpolate user input in SQL),
 * `direction` asc|desc, trimmed `search`.
 */
export function readListParams<S extends string>(
	args: Args,
	sorts: readonly S[],
	defaults: { sort: S; direction: SortDirection }
): ListQuery<S> {
	return {
		page: Math.max(1, args.integer('page', 1)),
		perPage: Math.min(MAX_PER_PAGE, Math.max(1, args.integer('perPage', DEFAULT_PER_PAGE))),
		sort: args.oneOf('sort', sorts, defaults.sort),
		direction: args.oneOf('direction', ['asc', 'desc'] as const, defaults.direction),
		search: args.string('search', '').trim()
	};
}
