/** Textes de dates du bénévolat, toujours dans le fuseau de l'évènement (FS RT-01). */
import { dayLabel, dayOf, timeRange, type Period } from '#lib/schedule/days.ts';

/** « sam. 27 mars, 14:00–18:00 » */
export const whenText = (period: Period, timeZone: string, locale: string): string =>
	`${dayLabel(dayOf(period.startsAt, timeZone), locale, 'short')}, ${timeRange(period, timeZone)}`;

/** « 12,5 » : heures, deux décimales au plus. */
export const hoursText = (hours: number, locale: string): string =>
	new Intl.NumberFormat(locale, { maximumFractionDigits: 2 }).format(hours);
