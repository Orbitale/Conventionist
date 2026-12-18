/** Dates, heures et durées du site public, toujours dans le fuseau de l'évènement (RT-01). */
import { formatDateTime } from '#lib/i18n/format.ts';
import { dayOf, timeOf } from './schedule.ts';

const capitalize = (text: string, locale: string) =>
	text.charAt(0).toLocaleUpperCase(locale) + text.slice(1);

/** `2027-03-06` → « Samedi 6 mars 2027 ». */
export function dayLabel(day: string, locale: string): string {
	return capitalize(
		formatDateTime(`${day}T12:00:00Z`, locale, 'UTC', {
			weekday: 'long',
			day: 'numeric',
			month: 'long',
			year: 'numeric'
		}),
		locale
	);
}

/** `2027-03-06` → « Sam. 6 mars » : onglets et listes. */
export function shortDayLabel(day: string, locale: string): string {
	return capitalize(
		formatDateTime(`${day}T12:00:00Z`, locale, 'UTC', {
			weekday: 'short',
			day: 'numeric',
			month: 'short'
		}),
		locale
	);
}

export type Period = { startsAt: string; endsAt: string };

/** « 14:00–18:00 ». */
export function timeRange(period: Period, timeZone: string): string {
	return `${timeOf(period.startsAt, timeZone)}–${timeOf(period.endsAt, timeZone)}`;
}

/** « Samedi 6 mars 2027, 14:00–18:00 ». */
export function longRange(period: Period, timeZone: string, locale: string): string {
	return `${dayLabel(dayOf(period.startsAt, timeZone), locale)}, ${timeRange(period, timeZone)}`;
}

/** Dates d'un évènement : « 6 mars 2027 » ou « 5 – 7 mars 2027 ». */
export function eventDates(period: Period, timeZone: string, locale: string): string {
	return capitalize(
		new Intl.DateTimeFormat(locale, {
			weekday: 'long',
			day: 'numeric',
			month: 'long',
			year: 'numeric',
			timeZone
		}).formatRange(new Date(period.startsAt), new Date(period.endsAt)),
		locale
	);
}

/** `Europe/Paris` → « Paris » ; `UTC` → « UTC ». */
export function zoneCity(timeZone: string): string {
	return (timeZone.split('/').pop() ?? timeZone).replace(/_/g, ' ');
}

/** 210 → « 3 h 30 » ; 45 → « 45 min ». */
export function durationLabel(minutes: number): string {
	const hours = Math.floor(minutes / 60);
	const rest = minutes % 60;
	if (hours === 0) return `${rest} min`;
	return rest === 0 ? `${hours} h` : `${hours} h ${String(rest).padStart(2, '0')}`;
}
