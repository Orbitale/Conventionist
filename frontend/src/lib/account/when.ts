/**
 * Dates de « Mon espace » (FS RT-01). L'API donne chaque instant avec le DÉCALAGE DU FUSEAU DE
 * L'ÉVÈNEMENT (`2027-03-06T14:00:00+01:00`) : la date et l'heure murales se lisent donc telles
 * quelles, sans connaître le nom du fuseau et sans passer par celui de l'appareil.
 */
import { dayLabel, shortDayLabel, type Period } from '#lib/site/format.ts';

export const wallDay = (iso: string): string => iso.slice(0, 10);
export const wallTime = (iso: string): string => iso.slice(11, 16);

export function hours(period: Period): string {
	return `${wallTime(period.startsAt)}–${wallTime(period.endsAt)}`;
}

/** « Samedi 6 mars 2027, 14:00–18:00 ». */
export function when(period: Period, locale: string): string {
	return `${dayLabel(wallDay(period.startsAt), locale)}, ${hours(period)}`;
}

/** « Sam. 6 mars, 14:00–18:00 » : lignes compactes. */
export function shortWhen(period: Period, locale: string): string {
	return `${shortDayLabel(wallDay(period.startsAt), locale)}, ${hours(period)}`;
}

export function isPast(period: Period, now: Date): boolean {
	return Date.parse(period.endsAt) <= now.getTime();
}

export function hasStarted(period: Period, now: Date): boolean {
	return Date.parse(period.startsAt) <= now.getTime();
}
