import type { SqlValue } from './driver.ts';

/** Conversions between SQLite storage and the JSON shapes of `#lib/types.ts`. */

const pad = (n: number) => String(n).padStart(2, '0');

/** Local wall-clock datetime as stored in SQLite: `YYYY-MM-DD HH:MM:SS`. */
export function formatDbDateTime(date: Date): string {
	return (
		`${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ` +
		`${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`
	);
}

const API_DATETIME = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/;

/**
 * `YYYY-MM-DDTHH:mm[:ss]` (API) → `YYYY-MM-DD HH:MM:SS` (DB), or `null` when invalid. Every field
 * is range-checked, including the day of the month (no roll-over: `2026-02-30` is refused, TS-1,
 * like Rust's chrono parsing).
 */
export function apiToDbDateTime(value: string): string | null {
	const match = API_DATETIME.exec(value);
	if (!match) {
		return null;
	}
	const [year, month, day, hour, minute, second] = match.slice(1).map((part) => Number(part ?? 0));
	const date = new Date(Date.UTC(year, month - 1, day));
	const realDay =
		date.getUTCFullYear() === year && date.getUTCMonth() === month - 1 && date.getUTCDate() === day;
	if (!realDay || hour > 23 || minute > 59 || second > 59) {
		return null;
	}
	return `${match[1]}-${match[2]}-${match[3]} ${match[4]}:${match[5]}:${match[6] ?? '00'}`;
}

/** `YYYY-MM-DD HH:MM:SS` (DB) → `YYYY-MM-DDTHH:MM:SS` (API). */
export function dbToApiDateTime(value: SqlValue): string {
	return String(value).replace(' ', 'T');
}

export function toBool(value: SqlValue): boolean {
	return Number(value) === 1;
}

export function fromBool(value: boolean): number {
	return value ? 1 : 0;
}

export function parseJson<T>(value: SqlValue, fallback: T): T {
	if (typeof value !== 'string' || value === '') {
		return fallback;
	}
	try {
		return JSON.parse(value) as T;
	} catch {
		return fallback;
	}
}

export function toNullableNumber(value: SqlValue): number | null {
	return value === null || value === undefined ? null : Number(value);
}

export function toNullableString(value: SqlValue): string | null {
	return value === null || value === undefined ? null : String(value);
}

/** Splits a `GROUP_CONCAT(..., ',')` of ids; ids never contain commas. */
export function splitIds(value: SqlValue): string[] {
	return typeof value === 'string' && value !== '' ? value.split(',') : [];
}

/** `%term%` with LIKE wildcards escaped; use with `LIKE ? ESCAPE '\'`. */
export function likePattern(term: string): string {
	return `%${term.replace(/[\\%_]/g, (c) => `\\${c}`)}%`;
}

export function newId(): string {
	return crypto.randomUUID();
}
