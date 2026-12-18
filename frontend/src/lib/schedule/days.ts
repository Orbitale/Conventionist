/**
 * Jours et heures d'un évènement, dans SON fuseau (FS PROG-R4, RT-01). Fonctions pures.
 *
 * Un « jour » est une chaîne `AAAA-MM-JJ`, une « heure au mur » une chaîne `AAAA-MM-JJTHH:MM`,
 * toutes deux lues dans le fuseau de l'évènement : c'est ce qu'échangent la frise et les URL.
 */
import { parseLocalInput, resolveZoned, toLocalInput } from '#lib/ui/time/event-time.ts';

const DAY_MS = 86_400_000;
/** Garde-fou : au-delà, la liste des jours n'est plus utilisable à l'écran. */
const MAX_DAYS = 366;

export type Period = { startsAt: string; endsAt: string };

/** Heure au mur d'un instant dans le fuseau de l'évènement. */
export const wallTime = (iso: string, timeZone: string): string => toLocalInput(iso, timeZone);

/** Jour (dans le fuseau de l'évènement) d'un instant. */
export const dayOf = (iso: string, timeZone: string): string =>
	toLocalInput(iso, timeZone).slice(0, 10);

/** Heure `HH:MM` d'un instant dans le fuseau de l'évènement. */
export const timeOf = (iso: string, timeZone: string): string =>
	toLocalInput(iso, timeZone).slice(11, 16);

export function isDay(value: unknown): value is string {
	if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return false;
	const date = new Date(`${value}T00:00:00Z`);
	return !Number.isNaN(date.getTime()) && date.toISOString().slice(0, 10) === value;
}

export function addDays(day: string, count: number): string {
	return new Date(Date.parse(`${day}T00:00:00Z`) + count * DAY_MS).toISOString().slice(0, 10);
}

/** Jours couverts par l'évènement ; une fin à minuit pile n'ajoute pas de jour. */
export function eventDays({ startsAt, endsAt }: Period, timeZone: string): string[] {
	const first = dayOf(startsAt, timeZone);
	const lastInstant = new Date(Math.max(Date.parse(startsAt), Date.parse(endsAt) - 1));
	const last = dayOf(lastInstant.toISOString(), timeZone);
	if (!isDay(first) || !isDay(last)) return [];
	const days: string[] = [];
	for (let day = first; day <= last && days.length < MAX_DAYS; day = addDays(day, 1)) {
		days.push(day);
	}
	return days;
}

/** Jour affiché par défaut : aujourd'hui pendant l'évènement, le premier avant, le dernier après. */
export function defaultDay(days: readonly string[], now: Date, timeZone: string): string {
	const today = dayOf(now.toISOString(), timeZone);
	if (days.includes(today)) return today;
	const last = days.at(-1) ?? today;
	return today > last ? last : (days[0] ?? today);
}

/** « samedi 27 mars 2027 » (ou court : « sam. 27 mars »). */
export function dayLabel(day: string, locale: string, style: 'long' | 'short' = 'long'): string {
	if (!isDay(day)) return day;
	const options: Intl.DateTimeFormatOptions =
		style === 'long'
			? { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }
			: { weekday: 'short', day: 'numeric', month: 'short' };
	return new Intl.DateTimeFormat(locale, { ...options, timeZone: 'UTC' }).format(
		new Date(`${day}T12:00:00Z`)
	);
}

/** « 10:00–12:00 » ; une fin un autre jour est signalée : « 22:00–01:00 (+1 j) ». */
export function timeRange({ startsAt, endsAt }: Period, timeZone: string, nextDay = '+1'): string {
	const range = `${timeOf(startsAt, timeZone)}–${timeOf(endsAt, timeZone)}`;
	return dayOf(startsAt, timeZone) === dayOf(endsAt, timeZone) ? range : `${range} (${nextDay})`;
}

/**
 * Heure au mur → instant ISO avec le décalage de l'évènement. Heure inexistante : `undefined`.
 * Heure ambiguë : la première occurrence, à montrer dans un `DateTimeField`, qui propose l'autre.
 */
export function fromWall(wall: string, timeZone: string): string | undefined {
	const parts = parseLocalInput(wall);
	if (!parts) return undefined;
	const resolution = resolveZoned(parts, timeZone);
	if (resolution.kind === 'ok') return resolution.iso;
	return resolution.kind === 'ambiguous' ? resolution.options[0] : undefined;
}

/**
 * Nouvelles bornes d'un élément déplacé ou redimensionné dans la frise. Une borne dont l'heure au mur
 * n'a pas bougé garde son instant exact ; `undefined` si une borne tombe sur une heure inexistante.
 */
export function movedPeriod(
	item: Period,
	start: string,
	end: string,
	timeZone: string
): Period | undefined {
	const bound = (iso: string, wall: string) =>
		wallTime(iso, timeZone) === wall ? iso : fromWall(wall, timeZone);
	const startsAt = bound(item.startsAt, start);
	const endsAt = bound(item.endsAt, end);
	return startsAt && endsAt ? { startsAt, endsAt } : undefined;
}

/** `Date` rendue par la frise (heure au mur portée par les composantes locales) → heure au mur. */
export function wallFromCalendarDate(date: Date): string {
	const pad = (value: number, length = 2) => String(value).padStart(length, '0');
	return (
		`${pad(date.getFullYear(), 4)}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}` +
		`T${pad(date.getHours())}:${pad(date.getMinutes())}`
	);
}

/** Vrai si les deux périodes se recoupent ; adjacentes (fin = début), elles ne se recoupent pas. */
export function overlapsInTime(a: Period, b: Period): boolean {
	return (
		Date.parse(a.startsAt) < Date.parse(b.endsAt) && Date.parse(b.startsAt) < Date.parse(a.endsAt)
	);
}

export const durationMinutes = ({ startsAt, endsAt }: Period): number =>
	Math.round((Date.parse(endsAt) - Date.parse(startsAt)) / 60_000);

/** Regroupe des éléments chronologiques par une clé, en gardant l'ordre. */
export function groupBy<T>(items: readonly T[], key: (item: T) => string): Array<[string, T[]]> {
	const groups = new Map<string, T[]>();
	for (const item of items) {
		const group = groups.get(key(item));
		if (group) group.push(item);
		else groups.set(key(item), [item]);
	}
	return [...groups];
}

/** Bornes horaires de la frise (`HH:00`) : au plus près des créneaux, 8 h – 20 h à défaut. */
export function gridBounds(
	periods: readonly Period[],
	timeZone: string,
	day: string
): { min: string; max: string } {
	let min = 8;
	let max = 20;
	for (const period of periods) {
		const start = wallTime(period.startsAt, timeZone);
		const end = wallTime(period.endsAt, timeZone);
		if (start.slice(0, 10) < day) min = 0;
		else min = Math.min(min, Number(start.slice(11, 13)));
		if (end.slice(0, 10) > day) {
			// Passe minuit : la frise se prolonge jusqu'à la fin, 30 h au plus.
			const extra = Number(end.slice(11, 13)) + (end.endsWith(':00') ? 0 : 1);
			max = Math.max(max, Math.min(30, 24 + extra));
		} else {
			max = Math.max(max, Number(end.slice(11, 13)) + (end.endsWith(':00') ? 0 : 1));
		}
	}
	return { min: `${String(min).padStart(2, '0')}:00`, max: `${String(max).padStart(2, '0')}:00` };
}

/** Garde l'heure au mur d'une valeur quand le fuseau choisi change (création, déplacement). */
export function rezone(iso: string, from: string, to: string): string {
	return iso === '' ? '' : (fromWall(wallTime(iso, from), to) ?? '');
}
