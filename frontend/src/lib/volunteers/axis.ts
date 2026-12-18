/** Axe horaire d'une frise d'un jour, en heures au mur du fuseau de l'évènement. Fonctions pures. */
import { wallTime, type Period } from '#lib/schedule/days.ts';

/** Heures pleines, `end` exclu ; au-delà de 24 : lendemain. */
export type Axis = { start: number; end: number };

const DAY_MS = 86_400_000;
const MIN_SPAN = 6;
/** Un créneau de nuit prolonge la frise jusqu'à 6 h du matin au plus. */
const MAX_END = 30;

/** Minutes depuis minuit du jour `day`, négatives la veille. */
export function minutesFrom(iso: string, timeZone: string, day: string): number {
	const wall = wallTime(iso, timeZone);
	const days = Math.round(
		(Date.parse(`${wall.slice(0, 10)}T00:00:00Z`) - Date.parse(`${day}T00:00:00Z`)) / DAY_MS
	);
	return days * 1440 + Number(wall.slice(11, 13)) * 60 + Number(wall.slice(14, 16));
}

/** Au plus près des éléments, six heures au moins ; 9 h – 18 h sans élément. */
export function axisOf(periods: readonly Period[], timeZone: string, day: string): Axis {
	if (periods.length === 0) return { start: 9, end: 18 };
	const starts = periods.map(({ startsAt }) => minutesFrom(startsAt, timeZone, day));
	const ends = periods.map(({ endsAt }) => minutesFrom(endsAt, timeZone, day));
	const start = Math.max(0, Math.floor(Math.min(...starts) / 60));
	const end = Math.min(MAX_END, Math.ceil(Math.max(...ends) / 60));
	if (end - start >= MIN_SPAN) return { start, end };
	const from = Math.max(0, Math.min(start, 24 - MIN_SPAN));
	return { start: from, end: Math.max(end, from + MIN_SPAN) };
}

/** Position en pourcentage de l'axe, coupée à ses bornes. */
export function positionOn(
	axis: Axis,
	period: Period,
	timeZone: string,
	day: string
): { left: number; width: number } {
	const total = (axis.end - axis.start) * 60;
	const clip = (minutes: number) => Math.min(total, Math.max(0, minutes - axis.start * 60));
	const from = clip(minutesFrom(period.startsAt, timeZone, day));
	const to = clip(minutesFrom(period.endsAt, timeZone, day));
	return { left: (from / total) * 100, width: ((to - from) / total) * 100 };
}
