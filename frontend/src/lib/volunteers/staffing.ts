/**
 * Calculs du bénévolat côté interface (FS BENO-04, BENO-07). Fonctions pures : l'API reste seule
 * juge (elle refait chaque contrôle sous verrou) ; ici on explique AVANT d'essayer.
 */
import {
	addDays,
	dayOf,
	durationMinutes,
	eventDays,
	overlapsInTime,
	type Period
} from '#lib/schedule/days.ts';
import type { AcceptedPerson, PersonAssignment, Post, Shift, Team } from './types.ts';

export type Staffed = Period & {
	minVolunteers: number;
	maxVolunteers?: number | null;
	filled: number;
};
export type Coverage = 'understaffed' | 'sufficient' | 'full';

export const missingOf = ({ minVolunteers, filled }: Pick<Staffed, 'minVolunteers' | 'filled'>) =>
	Math.max(0, minVolunteers - filled);

export function coverageOf({
	minVolunteers,
	maxVolunteers,
	filled
}: Omit<Staffed, keyof Period>): Coverage {
	if (filled < minVolunteers) return 'understaffed';
	return typeof maxVolunteers === 'number' && filled >= maxVolunteers ? 'full' : 'sufficient';
}

export const isOver = ({ endsAt }: Period, now: Date): boolean =>
	Date.parse(endsAt) <= now.getTime();

/** Jours de l'évènement, plus ceux de montage ou de démontage qui portent un créneau (BENO-R2). */
export function staffingDays(event: Period, shifts: readonly Period[], timeZone: string): string[] {
	const days = new Set(eventDays(event, timeZone));
	for (const shift of shifts) for (const day of eventDays(shift, timeZone)) days.add(day);
	return [...days].sort();
}

/** Jours proposés pour créer des créneaux : `margin` jours de montage et de démontage en plus. */
export function planningDays(event: Period, timeZone: string, margin = 2): string[] {
	const days = eventDays(event, timeZone);
	const [first, last] = [days[0], days.at(-1)];
	if (!first || !last) return days;
	const before = Array.from({ length: margin }, (_, index) => addDays(first, index - margin));
	const after = Array.from({ length: margin }, (_, index) => addDays(last, index + 1));
	return [...before, ...days, ...after];
}

export type Tally = {
	/** Créneaux non terminés pris en compte. */
	shifts: number;
	/** Somme des minimums. */
	needed: number;
	/** Besoins pourvus : un surplus sur un créneau ne masque pas un trou sur un autre. */
	covered: number;
	missing: number;
	hoursToFill: number;
	/** Créneaux déjà terminés. */
	over: number;
};

export function tally(shifts: readonly Staffed[], now: Date): Tally {
	const result: Tally = { shifts: 0, needed: 0, covered: 0, missing: 0, hoursToFill: 0, over: 0 };
	let minutes = 0;
	for (const shift of shifts) {
		if (isOver(shift, now)) {
			result.over += 1;
			continue;
		}
		const missing = missingOf(shift);
		result.shifts += 1;
		result.needed += shift.minVolunteers;
		result.missing += missing;
		minutes += missing * durationMinutes(shift);
	}
	result.covered = result.needed - result.missing;
	result.hoursToFill = Math.round((minutes / 60) * 100) / 100;
	return result;
}

export type Grouping = 'team' | 'place' | 'post';
export type MatrixRow = { id: string; label: string; cells: Tally[]; total: Tally };
export type Matrix = { days: string[]; rows: MatrixRow[]; totals: Tally[]; total: Tally };

/** Lieu d'un poste : emplacement du plan, ou texte libre (BENO-R1). */
export const placeOf = (
	post: Pick<Post, 'locationFullName' | 'freeLocation'> | undefined
): string => post?.locationFullName ?? post?.freeLocation ?? '';

/**
 * Couverture par groupe et par jour. Un créneau compte au jour de son début. `labels` fournit les
 * textes des groupes sans nom (sans équipe, sans lieu).
 */
export function coverageMatrix(
	{
		shifts,
		posts,
		teams
	}: { shifts: readonly Shift[]; posts: readonly Post[]; teams: readonly Team[] },
	{
		grouping,
		days,
		timeZone,
		now,
		labels
	}: {
		grouping: Grouping;
		days: string[];
		timeZone: string;
		now: Date;
		labels: { noTeam: string; noPlace: string };
	}
): Matrix {
	const byId = new Map(posts.map((post) => [post.id, post]));
	const groupOf = (shift: Shift): { id: string; label: string } => {
		const post = byId.get(shift.postId);
		if (grouping === 'post') return { id: shift.postId, label: shift.postName };
		if (grouping === 'team') {
			const team = teams.find(({ id }) => id === shift.teamId);
			return team ? { id: team.id, label: team.name } : { id: '', label: labels.noTeam };
		}
		const place = placeOf(post);
		return place
			? { id: post?.locationId ?? `free:${place}`, label: place }
			: { id: '', label: labels.noPlace };
	};

	const groups = new Map<string, { label: string; shifts: Shift[] }>();
	for (const shift of shifts) {
		const { id, label } = groupOf(shift);
		const group = groups.get(id);
		if (group) group.shifts.push(shift);
		else groups.set(id, { label, shifts: [shift] });
	}
	const perDay = (list: readonly Shift[]) =>
		days.map((day) =>
			tally(
				list.filter((shift) => dayOf(shift.startsAt, timeZone) === day),
				now
			)
		);
	const order = [...teams.map(({ id }) => id)];
	const rows = [...groups]
		.map(([id, group]) => ({
			id,
			label: group.label,
			cells: perDay(group.shifts),
			total: tally(group.shifts, now)
		}))
		.sort((a, b) => {
			// Groupe sans nom en dernier ; équipes dans leur ordre, le reste par nom.
			if ((a.id === '') !== (b.id === '')) return a.id === '' ? 1 : -1;
			return grouping === 'team'
				? order.indexOf(a.id) - order.indexOf(b.id)
				: a.label.localeCompare(b.label);
		});
	return { days, rows, totals: perDay(shifts), total: tally(shifts, now) };
}

/** Créneaux en manque, terminés exclus : début croissant, puis manque décroissant (BENO-04). */
export function understaffed<T extends Staffed>(shifts: readonly T[], now: Date): T[] {
	return shifts
		.filter((shift) => !isOver(shift, now) && missingOf(shift) > 0)
		.sort((a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt) || missingOf(b) - missingOf(a));
}

export type Segment = Period & { needed: number; filled: number };

/** Réunit les tranches de 30 minutes voisines de même besoin et de même effectif. */
export function mergeSlices(
	slices: ReadonlyArray<{ startsAt: string; needed: number; filled: number }>
): Segment[] {
	const HALF_HOUR = 1_800_000;
	const segments: Segment[] = [];
	for (const slice of slices) {
		const endsAt = new Date(Date.parse(slice.startsAt) + HALF_HOUR).toISOString();
		const last = segments.at(-1);
		if (
			last &&
			Date.parse(last.endsAt) === Date.parse(slice.startsAt) &&
			last.needed === slice.needed &&
			last.filled === slice.filled
		) {
			last.endsAt = endsAt;
		} else {
			segments.push({ ...slice, endsAt });
		}
	}
	return segments;
}

// ---- Affecter une personne (BENO-07) ----

const ACTIVE = new Set(['assigned', 'present', 'done']);
export const isActive = ({ status }: { status: string }): boolean => ACTIVE.has(status);

/** La plage est couverte par les disponibilités ; aucune déclarée = rien ne s'y oppose. */
export function isAvailable(availabilities: readonly Period[], period: Period): boolean {
	if (availabilities.length === 0) return true;
	const end = Date.parse(period.endsAt);
	let reached = Date.parse(period.startsAt);
	for (const range of [...availabilities].sort(
		(a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt)
	)) {
		if (Date.parse(range.startsAt) <= reached)
			reached = Math.max(reached, Date.parse(range.endsAt));
	}
	return reached >= end;
}

export type Availability = 'yes' | 'undeclared' | 'no';
export type WishMatch = 'shift' | 'range' | 'post' | 'none';
export type Fit = {
	assigned: boolean;
	/** Affectations actives qui se recoupent avec le créneau. */
	clashes: PersonAssignment[];
	availability: Availability;
	wish: WishMatch;
	hours: number;
	/** `ready` : affectable tel quel ; `force` : hors disponibilités ; `blocked` : impossible. */
	verdict: 'ready' | 'force' | 'blocked';
};

export const plannedHours = (assignments: readonly PersonAssignment[]): number =>
	Math.round(
		(assignments.filter(isActive).reduce((sum, item) => sum + durationMinutes(item), 0) / 60) * 100
	) / 100;

export function fitOf(
	person: Pick<AcceptedPerson, 'availabilities' | 'assignments' | 'wishes'>,
	shift: Pick<Shift, 'id' | 'postId' | 'startsAt' | 'endsAt'>
): Fit {
	const active = person.assignments.filter(isActive);
	const clashes = active.filter((item) => item.shiftId !== shift.id && overlapsInTime(item, shift));
	const assigned = active.some((item) => item.shiftId === shift.id);
	const availability: Availability =
		person.availabilities.length === 0
			? 'undeclared'
			: isAvailable(person.availabilities, shift)
				? 'yes'
				: 'no';
	const pending = person.wishes.filter(({ status }) => status === 'pending');
	const wish: WishMatch = pending.some((item) => item.shiftId === shift.id)
		? 'shift'
		: pending.some((item) => item.postId === shift.postId && overlapsInTime(item, shift))
			? 'range'
			: pending.some((item) => item.postId === shift.postId)
				? 'post'
				: 'none';
	return {
		assigned,
		clashes,
		availability,
		wish,
		hours: plannedHours(person.assignments),
		verdict: assigned || clashes.length > 0 ? 'blocked' : availability === 'no' ? 'force' : 'ready'
	};
}

const VERDICT = { ready: 0, force: 1, blocked: 2 };
const WISH = { shift: 0, range: 1, post: 2, none: 3 };
const AVAILABILITY = { yes: 0, undeclared: 1, no: 2 };

/**
 * Personnes à proposer pour un créneau : affectables d'abord, puis celles qui le souhaitent, puis
 * les disponibilités déclarées, puis les moins chargées. Les personnes déjà sur le créneau sont omises.
 */
export function rankPeople<T extends AcceptedPerson>(
	people: readonly T[],
	shift: Pick<Shift, 'id' | 'postId' | 'startsAt' | 'endsAt'>
): Array<{ person: T; fit: Fit }> {
	return people
		.map((person) => ({ person, fit: fitOf(person, shift) }))
		.filter(({ fit }) => !fit.assigned)
		.sort(
			(a, b) =>
				VERDICT[a.fit.verdict] - VERDICT[b.fit.verdict] ||
				WISH[a.fit.wish] - WISH[b.fit.wish] ||
				AVAILABILITY[a.fit.availability] - AVAILABILITY[b.fit.availability] ||
				a.fit.hours - b.fit.hours ||
				a.person.name.localeCompare(b.person.name)
		);
}

/** Créneaux à proposer à une personne : en manque d'abord, sans conflit, complets exclus. */
export function rankShifts<T extends Shift>(
	person: Pick<AcceptedPerson, 'availabilities' | 'assignments' | 'wishes'>,
	shifts: readonly T[],
	now: Date
): Array<{ shift: T; fit: Fit }> {
	return shifts
		.filter((shift) => !isOver(shift, now) && coverageOf(shift) !== 'full')
		.map((shift) => ({ shift, fit: fitOf(person, shift) }))
		.filter(({ fit }) => fit.verdict !== 'blocked')
		.sort(
			(a, b) =>
				VERDICT[a.fit.verdict] - VERDICT[b.fit.verdict] ||
				WISH[a.fit.wish] - WISH[b.fit.wish] ||
				Number(missingOf(b.shift) > 0) - Number(missingOf(a.shift) > 0) ||
				Date.parse(a.shift.startsAt) - Date.parse(b.shift.startsAt)
		);
}

/** Créneaux du même poste proches d'une plage proposée : qui se recoupent, sinon le même jour. */
export function neighbours<T extends Shift>(
	wish: Period & { postId: string },
	shifts: readonly T[],
	timeZone: string
): T[] {
	const day = dayOf(wish.startsAt, timeZone);
	const distance = (shift: T) => Math.abs(Date.parse(shift.startsAt) - Date.parse(wish.startsAt));
	return shifts
		.filter(
			(shift) =>
				shift.postId === wish.postId &&
				(overlapsInTime(shift, wish) || dayOf(shift.startsAt, timeZone) === day)
		)
		.sort(
			(a, b) =>
				Number(overlapsInTime(b, wish)) - Number(overlapsInTime(a, wish)) ||
				distance(a) - distance(b)
		);
}

// ---- Jour J (BENO-10) ----

export type DayPhase = 'expected' | 'late' | 'present' | 'overdue' | 'upcoming' | 'closed';

/**
 * Où en est une affectation à l'instant `now` : attendue sous peu (30 min), en retard, sur place,
 * départ à pointer (créneau fini), à venir, ou réglée (partie, absente).
 */
export function phaseOf(assignment: Period & { status: string }, now: Date): DayPhase {
	const time = now.getTime();
	const start = Date.parse(assignment.startsAt);
	const end = Date.parse(assignment.endsAt);
	if (assignment.status === 'present') return time >= end ? 'overdue' : 'present';
	if (assignment.status !== 'assigned') return 'closed';
	if (time >= start) return 'late';
	return start - time <= 30 * 60_000 ? 'expected' : 'upcoming';
}

/** Plages en lanes : deux éléments qui se recoupent ne partagent pas la même ligne de la frise. */
export function lanes<T extends Period>(items: readonly T[]): Array<{ item: T; lane: number }> {
	const ends: number[] = [];
	return [...items]
		.sort((a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt))
		.map((item) => {
			const start = Date.parse(item.startsAt);
			const free = ends.findIndex((end) => end <= start);
			const lane = free === -1 ? ends.length : free;
			ends[lane] = Date.parse(item.endsAt);
			return { item, lane };
		});
}
