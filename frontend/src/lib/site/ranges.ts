/**
 * Plages horaires saisies par une personne bénévole (FS BEN-02, BEN-03) : un jour, une heure de
 * début, une heure de fin. Une fin avant le début veut dire « le lendemain » (service de nuit).
 * Une heure répétée (passage à l'heure d'hiver) demande de choisir
 * l'occurrence (RT-01). Fonctions pures.
 */
import { parseLocalInput, resolveZoned, type ZonedResolution } from '#lib/ui/time/event-time.ts';
import { addDays, dayOf, timeOf } from './schedule.ts';

/** Heure répétée au passage à l'heure d'hiver : la première ou la seconde occurrence. */
export type Occurrence = 0 | 1;

export type RangeDraft = {
	/** Clé d'affichage stable. */
	key: string;
	day: string;
	from: string;
	to: string;
	/** Occurrence choisie quand l'heure existe deux fois ce jour-là (RT-01). */
	fromOccurrence?: Occurrence;
	toOccurrence?: Occurrence;
	/** Précision libre sur un horaire proposé (BEN-01). */
	comment?: string;
};

type DraftTimes = Pick<RangeDraft, 'day' | 'from' | 'to' | 'fromOccurrence' | 'toOccurrence'>;

export type ResolvedRange = { startsAt: string; endsAt: string };
/**
 * `incomplete` : champ vide ; `empty` : durée nulle ; `time` : heure inexistante ; `ambiguous` :
 * heure répétée, occurrence à choisir ; `order` : fin avant le début ; `past` : déjà passée.
 */
export type RangeProblem = 'incomplete' | 'empty' | 'time' | 'ambiguous' | 'order' | 'past';

function resolve(day: string, time: string, timeZone: string): ZonedResolution | undefined {
	const parts = parseLocalInput(`${day}T${time}`);
	return parts && resolveZoned(parts, timeZone);
}

export function endsNextDay(draft: Pick<RangeDraft, 'from' | 'to'>): boolean {
	return draft.from !== '' && draft.to !== '' && draft.to < draft.from;
}

const endDay = (draft: Pick<RangeDraft, 'day' | 'from' | 'to'>): string =>
	endsNextDay(draft) ? addDays(draft.day, 1) : draft.day;

/** Heures de la plage qui existent deux fois : les deux instants possibles, dans l'ordre. */
export function ambiguousTimes(
	draft: DraftTimes,
	timeZone: string
): { from?: [string, string]; to?: [string, string] } {
	const from = draft.day && draft.from ? resolve(draft.day, draft.from, timeZone) : undefined;
	const to = draft.day && draft.to ? resolve(endDay(draft), draft.to, timeZone) : undefined;
	return {
		...(from?.kind === 'ambiguous' ? { from: from.options } : {}),
		...(to?.kind === 'ambiguous' ? { to: to.options } : {})
	};
}

function instant(
	resolution: ZonedResolution | undefined,
	occurrence: Occurrence | undefined
): { iso: string } | RangeProblem {
	if (!resolution || resolution.kind === 'nonexistent') return 'time';
	if (resolution.kind === 'ok') return { iso: resolution.iso };
	return occurrence === undefined ? 'ambiguous' : { iso: resolution.options[occurrence] };
}

export function resolveRange(
	draft: DraftTimes,
	timeZone: string,
	now?: Date
): ResolvedRange | RangeProblem {
	if (!draft.day || !draft.from || !draft.to) return 'incomplete';
	if (draft.from === draft.to) return 'empty';
	const start = instant(resolve(draft.day, draft.from, timeZone), draft.fromOccurrence);
	if (typeof start === 'string') return start;
	const end = instant(resolve(endDay(draft), draft.to, timeZone), draft.toOccurrence);
	if (typeof end === 'string') return end;
	if (Date.parse(end.iso) <= Date.parse(start.iso)) return 'order';
	if (now && Date.parse(end.iso) <= now.getTime()) return 'past';
	return { startsAt: start.iso, endsAt: end.iso };
}

/** Changement du jour ou d'une heure : une occurrence déjà choisie ne vaut plus. */
export function editRange<T extends RangeDraft>(
	draft: T,
	change: Partial<Pick<RangeDraft, 'day' | 'from' | 'to'>>
): T {
	const next = { ...draft, ...change };
	if (change.day !== undefined || change.from !== undefined) delete next.fromOccurrence;
	// L'heure de début décide aussi si la fin est le lendemain.
	delete next.toOccurrence;
	return next;
}

function occurrenceOf(iso: string, options: [string, string] | undefined): Occurrence | undefined {
	if (!options) return undefined;
	return Date.parse(iso) === Date.parse(options[1]) ? 1 : 0;
}

export function draftOf(range: ResolvedRange, key: string, timeZone: string): RangeDraft {
	const draft: RangeDraft = {
		key,
		day: dayOf(range.startsAt, timeZone),
		from: timeOf(range.startsAt, timeZone),
		to: timeOf(range.endsAt, timeZone)
	};
	const options = ambiguousTimes(draft, timeZone);
	const from = occurrenceOf(range.startsAt, options.from);
	const to = occurrenceOf(range.endsAt, options.to);
	return {
		...draft,
		...(from === undefined ? {} : { fromOccurrence: from }),
		...(to === undefined ? {} : { toOccurrence: to })
	};
}

/**
 * Jours proposés : ceux de l'évènement, plus deux jours avant et après (montage, démontage),
 * sans les jours passés.
 */
export function volunteerDays(
	days: readonly string[],
	now: Date,
	timeZone: string,
	margin = 2
): { day: string; phase: 'before' | 'event' | 'after' }[] {
	const first = days[0];
	const last = days[days.length - 1];
	if (first === undefined || last === undefined) return [];
	const today = dayOf(now, timeZone);
	const all = [
		...Array.from({ length: margin }, (_unused, index) => ({
			day: addDays(first, index - margin),
			phase: 'before' as const
		})),
		...days.map((day) => ({ day, phase: 'event' as const })),
		...Array.from({ length: margin }, (_unused, index) => ({
			day: addDays(last, index + 1),
			phase: 'after' as const
		}))
	];
	return all.filter(({ day }) => day >= today);
}
