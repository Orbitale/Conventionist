/**
 * Programme personnel (FS CPT-07, INS-05) : inscriptions, séances animées et créneaux bénévoles
 * réunis, par jour, avec les conflits d'horaire. Fonctions pures.
 */
import type { ScheduleItem } from './types.ts';
import { wallDay } from './when.ts';

export type AgendaEntry = {
	item: ScheduleItem;
	/** Autres engagements qui se recoupent avec celui-ci. */
	conflicts: ScheduleItem[];
};
export type AgendaDay = { day: string; entries: AgendaEntry[] };

const CANCELLED = new Set(['cancelled', 'cancelled_by_organizer', 'resigned', 'removed']);

/** L'engagement tient toujours (une séance ou une inscription annulée n'occupe plus personne). */
export function isActive(item: Pick<ScheduleItem, 'status'>): boolean {
	return !CANCELLED.has(item.status);
}

type Period = Pick<ScheduleItem, 'startsAt' | 'endsAt'>;

/** Deux périodes se recoupent si elles partagent plus qu'une borne. */
export function overlaps(a: Period, b: Period): boolean {
	return (
		Date.parse(a.startsAt) < Date.parse(b.endsAt) && Date.parse(b.startsAt) < Date.parse(a.endsAt)
	);
}

/**
 * À venir (ou en cours), par jour. Une inscription annulée par la personne disparaît ; ce que
 * l'ORGANISATION a annulé reste affiché : la personne doit le voir.
 */
export function buildAgenda(items: readonly ScheduleItem[], now: Date): AgendaDay[] {
	const upcoming = items
		.filter((item) => Date.parse(item.endsAt) > now.getTime())
		.filter((item) => isActive(item) || cancelledByOthers(item))
		.sort(
			(a, b) =>
				Date.parse(a.startsAt) - Date.parse(b.startsAt) ||
				Date.parse(a.endsAt) - Date.parse(b.endsAt) ||
				a.title.localeCompare(b.title)
		);
	const active = upcoming.filter(isActive);
	const days: AgendaDay[] = [];
	for (const item of upcoming) {
		const conflicts = isActive(item)
			? active.filter((other) => other !== item && overlaps(item, other))
			: [];
		const day = wallDay(item.startsAt);
		const last = days[days.length - 1];
		if (last?.day === day) last.entries.push({ item, conflicts });
		else days.push({ day, entries: [{ item, conflicts }] });
	}
	return days;
}

export function cancelledByOthers(item: Pick<ScheduleItem, 'kind' | 'status'>): boolean {
	return (
		item.status === 'cancelled_by_organizer' ||
		(item.kind === 'hosting' && item.status === 'cancelled')
	);
}

/** Nombre de conflits distincts (une paire compte une fois). */
export function conflictCount(days: readonly AgendaDay[]): number {
	return (
		days.reduce(
			(total, { entries }) =>
				total + entries.reduce((sum, { conflicts }) => sum + conflicts.length, 0),
			0
		) / 2
	);
}
