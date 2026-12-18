function parse(value: string): Date {
	return new Date(value.length === 10 ? `${value}T00:00:00` : value);
}

/**
 * Q-36: the one date-time format of the application (public site, back office, calendar):
 * `YYYY-MM-DDTHH:mm:ss` (local wall-clock, see `#lib/types.ts`) → localised medium date + short
 * time ("Mar 25, 2027, 9:00 AM", "25 mars 2027, 09:00").
 */
const DATE_TIME: Intl.DateTimeFormatOptions = { dateStyle: 'medium', timeStyle: 'short' };

export function formatDateTime(value: string | null | undefined, locale: string): string {
	if (!value) {
		return '';
	}
	const date = parse(value.replace(' ', 'T'));
	if (Number.isNaN(date.getTime())) {
		return value;
	}
	return new Intl.DateTimeFormat(locale, DATE_TIME).format(date);
}

/**
 * Period of a time slot in the same format as `formatDateTime`, the date written once when both
 * ends are on the same day ("Mar 25, 2027, 9:00 – 11:00 AM").
 */
export function formatDateTimeRange(
	start: string | null | undefined,
	end: string | null | undefined,
	locale: string
): string {
	if (!start || !end) {
		return formatDateTime(start || end, locale);
	}
	const from = parse(start.replace(' ', 'T'));
	const to = parse(end.replace(' ', 'T'));
	if (Number.isNaN(from.getTime()) || Number.isNaN(to.getTime()) || to < from) {
		return `${formatDateTime(start, locale)}${RANGE_SEPARATOR}${formatDateTime(end, locale)}`;
	}
	// ICU puts narrow/thin no-break spaces around the dash and before AM/PM; `format` does not.
	return normalizeRange(new Intl.DateTimeFormat(locale, DATE_TIME).formatRange(from, to));
}

export function formatDate(value: string | null | undefined, locale: string): string {
	if (!value) {
		return '';
	}
	const date = new Date(value.length === 10 ? `${value}T00:00:00` : value);
	if (Number.isNaN(date.getTime())) {
		return value;
	}
	return new Intl.DateTimeFormat(locale, { dateStyle: 'long' }).format(date);
}

/** Medium date without time (legacy `format_datetime('medium', 'none')`). */
export function formatDateMedium(value: string | null | undefined, locale: string): string {
	if (!value) {
		return '';
	}
	const date = parse(value);
	if (Number.isNaN(date.getTime())) {
		return value;
	}
	return new Intl.DateTimeFormat(locale, { dateStyle: 'medium' }).format(date);
}

/** Short time (legacy `format_datetime('none', 'short')`). */
export function formatTime(value: string | null | undefined, locale: string): string {
	if (!value) {
		return '';
	}
	const date = parse(value);
	if (Number.isNaN(date.getTime())) {
		return value;
	}
	return new Intl.DateTimeFormat(locale, { timeStyle: 'short' }).format(date);
}

/** Separator of every range of the application (QUIRKS-2 Q-36: the same en dash everywhere). */
export const RANGE_SEPARATOR = ' – ';

/** Q-36: time range of one day ("9:00 – 10:00 AM", "09:00 – 10:00"), as the back office writes it. */
export function formatTimeRange(
	start: string | null | undefined,
	end: string | null | undefined,
	locale: string
): string {
	if (!start || !end) {
		return formatTime(start || end, locale);
	}
	const from = parse(start.replace(' ', 'T'));
	const to = parse(end.replace(' ', 'T'));
	if (Number.isNaN(from.getTime()) || Number.isNaN(to.getTime()) || to < from) {
		return `${formatTime(start, locale)}${RANGE_SEPARATOR}${formatTime(end, locale)}`;
	}
	return normalizeRange(
		new Intl.DateTimeFormat(locale, { timeStyle: 'short' }).formatRange(from, to)
	);
}

/** Q-36: period of an event in medium dates ("Mar 25, 2027 – Mar 27, 2027"). */
export function formatDateRange(
	start: string | null | undefined,
	end: string | null | undefined,
	locale: string
): string {
	const from = formatDateMedium(start, locale);
	const to = formatDateMedium(end, locale);
	return from && to ? `${from}${RANGE_SEPARATOR}${to}` : from || to;
}

/** ICU writes ranges with narrow/thin no-break spaces around the dash: plain spaces, one dash. */
function normalizeRange(text: string): string {
	return text.replace(/[\u202f\u2009]/g, ' ').replace(/\s*[–-]\s*/, RANGE_SEPARATOR);
}

/**
 * Value of an `<input type="datetime-local">` (`YYYY-MM-DDTHH:mm`) from a backend datetime, and
 * back (`YYYY-MM-DDTHH:mm:ss`, the command contract).
 */
export function toDateTimeInput(value: string | null | undefined): string {
	return value ? value.replace(' ', 'T').slice(0, 16) : '';
}

export function fromDateTimeInput(value: string | null | undefined): string {
	if (!value) {
		return '';
	}
	return value.length === 16 ? `${value}:00` : value;
}

/** `YYYY-MM-DDTHH:mm:ss` of a `Date`, local wall-clock time (no timezone conversion, OQ-011). */
export function toLocalDateTime(date: Date): string {
	const pad = (n: number) => String(n).padStart(2, '0');
	return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
}

/** Legacy `striptags|slice(0, 150)` + `(…)`. */
export function excerpt(text: string | null | undefined, length = 150): string {
	if (!text) {
		return '';
	}
	const plain = text
		.replace(/<[^>]*>/g, '')
		.replace(/\s+/g, ' ')
		.trim();
	return plain.length > length ? `${plain.slice(0, length)}(…)` : plain;
}
