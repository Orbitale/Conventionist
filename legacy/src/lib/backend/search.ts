import type { SqlValue } from './driver.ts';
import { likePattern } from './sql.ts';

/**
 * Text search of the `list_*` commands (QUIRKS-1 Q-16), identical in the three backends
 * (docs/COMMANDS.md §1.2 "Search"):
 *
 * - the search string is split on runs of Unicode white space (`/\s+/u`, Rust
 *   `split(is_js_whitespace)`), empty terms dropped;
 * - every term must match (AND), each one in at least one of the searched columns (OR);
 * - a term matches a column when `search_fold(column) LIKE '%' || search_fold(term) || '%'`
 *   (`%`, `_` and `\` of the term escaped, `ESCAPE '\'`); a NULL column never matches.
 *
 * `search_fold` is an SQL function registered on every connection (node:sqlite, sql.js, and
 * rusqlite in Rust) that runs `searchFold()` below.
 */
export const SEARCH_FOLD_FUNCTION = 'search_fold';

/**
 * Case- and accent-insensitive form of a text, exactly (Rust mirrors it step by step):
 * 1. Unicode NFKD decomposition (`String.prototype.normalize('NFKD')`, Rust
 *    `unicode_normalization::UnicodeNormalization::nfkd`);
 * 2. every combining mark removed (General_Category `M` = Mn | Mc | Me: `/\p{M}/gu`, Rust
 *    `unicode_normalization::char::is_combining_mark`);
 * 3. full Unicode lowercase (`toLowerCase()`, Rust `str::to_lowercase`);
 * 4. `æ` → `ae`, `œ` → `oe`, `ß` → `ss`, `ø` → `o`, `đ` → `d`, `ł` → `l` (letters NFKD does not
 *    decompose; applied after lowercasing, so `Æ`, `Œ`, `Ø`, `Đ`, `Ł` are covered too).
 * `null` stays `null`; any other non-string value is first converted with `String()` (numbers).
 */
export function searchFold(value: SqlValue | undefined): string | null {
	if (value === null || value === undefined) {
		return null;
	}
	const text = typeof value === 'string' ? value : String(value);
	return text
		.normalize('NFKD')
		.replace(/\p{M}/gu, '')
		.toLowerCase()
		.replace(/[æœßøđł]/g, (c) => FOLDED_LETTERS[c]);
}

const FOLDED_LETTERS: Record<string, string> = {
	æ: 'ae',
	œ: 'oe',
	ß: 'ss',
	ø: 'o',
	đ: 'd',
	ł: 'l'
};

/** The search terms of a search string (white-space separated, empty ones dropped). */
export function searchTerms(search: string): string[] {
	return search.split(/\s+/u).filter((term) => term !== '');
}

/**
 * SQL condition + parameters of a search on `columns` (column expressions, never user input), or
 * `null` when there is nothing to search.
 */
export function searchCondition(
	search: string,
	columns: readonly string[]
): { sql: string; params: SqlValue[] } | null {
	const terms = searchTerms(search);
	if (!terms.length || !columns.length) {
		return null;
	}
	const params: SqlValue[] = [];
	const clauses = terms.map((term) => {
		const pattern = likePattern(searchFold(term) as string);
		params.push(...columns.map(() => pattern));
		return `(${columns
			.map((column) => `${SEARCH_FOLD_FUNCTION}(${column}) LIKE ? ESCAPE '\\'`)
			.join(' OR ')})`;
	});
	return { sql: `(${clauses.join(' AND ')})`, params };
}
