/**
 * Affichage des dates et des nombres dans la langue de l'interface. Pour une date d'ÉVÈNEMENT,
 * toujours passer le fuseau de l'évènement (FS RT-01) : voir aussi `ui/time/event-time.ts`.
 */
export function formatDateTime(
	value: Date | string | number,
	locale: string,
	timeZone?: string,
	options: Intl.DateTimeFormatOptions = { dateStyle: 'medium', timeStyle: 'short' }
): string {
	const date = value instanceof Date ? value : new Date(value);
	if (Number.isNaN(date.getTime())) return '';
	return new Intl.DateTimeFormat(locale, { ...options, ...(timeZone ? { timeZone } : {}) }).format(
		date
	);
}

export function formatDate(
	value: Date | string | number,
	locale: string,
	timeZone?: string
): string {
	return formatDateTime(value, locale, timeZone, { dateStyle: 'long' });
}

export function formatNumber(value: number, locale: string): string {
	return new Intl.NumberFormat(locale).format(value);
}
