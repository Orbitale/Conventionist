/**
 * Règles d'affichage du programme public (FS PUB-03 à PUB-07), en fonctions PURES : découpage par
 * jour et par heure, jour affiché par défaut, « en ce moment » et « à suivre », état d'une séance,
 * filtres et leur écriture dans l'URL.
 *
 * Les filtres sont appliqués ICI, sur la journée complète déjà lue, avec les mêmes règles que
 * l'API : ils marchent donc aussi hors ligne, sur un programme déjà vu (HL-02, HL-05).
 */
import { toZonedParts } from '#lib/ui/time/event-time.ts';
import type { PublicLocation, PublicSession } from './types.ts';

const MINUTE = 60_000;

const pad = (value: number) => String(value).padStart(2, '0');

/** Jour civil `AAAA-MM-JJ` d'un instant, dans le fuseau de l'évènement. */
export function dayOf(value: string | Date, timeZone: string): string {
	const parts = toZonedParts(value instanceof Date ? value : new Date(value), timeZone);
	return `${parts.year}-${pad(parts.month)}-${pad(parts.day)}`;
}

/** Heure `HH:MM` d'un instant, dans le fuseau de l'évènement. */
export function timeOf(value: string | Date, timeZone: string): string {
	const parts = toZonedParts(value instanceof Date ? value : new Date(value), timeZone);
	return `${pad(parts.hour)}:${pad(parts.minute)}`;
}

/** Jour civil décalé de `count` jours, sans dépendre d'un fuseau. */
export function addDays(day: string, count: number): string {
	const date = new Date(`${day}T00:00:00Z`);
	date.setUTCDate(date.getUTCDate() + count);
	return date.toISOString().slice(0, 10);
}

/**
 * Jour affiché à l'ouverture (PUB-03) : aujourd'hui pendant l'évènement (dans SON fuseau), le
 * premier jour avant, le dernier après. Un jour demandé inconnu est ignoré.
 */
export function defaultDay(
	days: readonly string[],
	now: Date,
	timeZone: string,
	requested?: string | null
): string | undefined {
	if (requested && days.includes(requested)) return requested;
	const first = days[0];
	const last = days[days.length - 1];
	if (first === undefined || last === undefined) return undefined;
	const today = dayOf(now, timeZone);
	if (today <= first) return first;
	if (today >= last) return last;
	// Jour sans programme au milieu de l'évènement : le prochain jour ouvert.
	return days.find((day) => day >= today) ?? last;
}

export function sortSessions<T extends Pick<PublicSession, 'startsAt' | 'endsAt' | 'title'>>(
	sessions: readonly T[]
): T[] {
	return [...sessions].sort(
		(a, b) =>
			Date.parse(a.startsAt) - Date.parse(b.startsAt) ||
			Date.parse(a.endsAt) - Date.parse(b.endsAt) ||
			a.title.localeCompare(b.title)
	);
}

export type Group<T> = { key: string; sessions: T[] };

function groupBy<T>(items: readonly T[], keyOf: (item: T) => string): Group<T>[] {
	const groups: Group<T>[] = [];
	for (const item of items) {
		const key = keyOf(item);
		const last = groups[groups.length - 1];
		if (last?.key === key) last.sessions.push(item);
		else groups.push({ key, sessions: [item] });
	}
	return groups;
}

/**
 * Séances par jour. Une séance qui passe minuit reste au jour où elle COMMENCE (PUB-03).
 */
export function groupByDay(sessions: readonly PublicSession[], timeZone: string) {
	return groupBy(sortSessions(sessions), (session) => dayOf(session.startsAt, timeZone));
}

/** Séances d'une journée, par heure de début (`HH:MM`). */
export function groupByTime(sessions: readonly PublicSession[], timeZone: string) {
	return groupBy(sortSessions(sessions), (session) => timeOf(session.startsAt, timeZone));
}

export function durationMinutes(session: Pick<PublicSession, 'startsAt' | 'endsAt'>): number {
	return Math.max(
		0,
		Math.round((Date.parse(session.endsAt) - Date.parse(session.startsAt)) / MINUTE)
	);
}

/** Vrai si la séance finit un autre jour ; finir à minuit pile n'en est pas un. */
export function crossesMidnight(
	session: Pick<PublicSession, 'startsAt' | 'endsAt'>,
	timeZone: string
): boolean {
	const lastMoment = new Date(Date.parse(session.endsAt) - MINUTE);
	return dayOf(session.startsAt, timeZone) !== dayOf(lastMoment, timeZone);
}

/**
 * Ce qu'une personne peut faire d'une séance :
 * - `cancelled` : annulée ; `finished` : terminée ; `ongoing` : commencée, inscriptions closes ;
 * - `free` : entrée libre ; `full` : complet ; `closed` : inscriptions fermées ; `open` : ouvertes.
 */
export type SessionState =
	'cancelled' | 'finished' | 'ongoing' | 'free' | 'full' | 'closed' | 'open';

export function sessionState(session: PublicSession, now: Date): SessionState {
	if (session.status === 'cancelled') return 'cancelled';
	if (Date.parse(session.endsAt) <= now.getTime()) return 'finished';
	if (session.access === 'free') return 'free';
	if (Date.parse(session.startsAt) <= now.getTime()) return 'ongoing';
	if (session.full) return 'full';
	return session.registrationsOpen ? 'open' : 'closed';
}

/** Premières séances à montrer : celles en cours ou à venir, sinon le début du jour. */
export function excerptOf(
	sessions: readonly PublicSession[],
	now: Date,
	count: number
): PublicSession[] {
	const sorted = sortSessions(sessions);
	const ahead = sorted.filter(({ endsAt }) => Date.parse(endsAt) > now.getTime());
	return (ahead.length > 0 ? ahead : sorted).slice(0, count);
}

export type NowAndNext = { now: PublicSession[]; next: PublicSession[] };

/**
 * « En ce moment » : séances commencées et pas finies. « À suivre » : toutes celles qui partagent
 * la prochaine heure de début (PUB-07). Les séances annulées n'y figurent pas.
 */
export function nowAndNext(sessions: readonly PublicSession[], now: Date): NowAndNext {
	const instant = now.getTime();
	const planned = sortSessions(sessions.filter((session) => session.status === 'planned'));
	const coming = planned.filter((session) => Date.parse(session.startsAt) > instant);
	const nextStart = coming[0] ? Date.parse(coming[0].startsAt) : undefined;
	return {
		now: planned.filter(
			(session) => Date.parse(session.startsAt) <= instant && Date.parse(session.endsAt) > instant
		),
		next: coming.filter((session) => Date.parse(session.startsAt) === nextStart)
	};
}

export const ACTIVITY_TYPES = [
	'role_playing_game',
	'board_game',
	'concert',
	'talk',
	'workshop',
	'other'
] as const satisfies readonly PublicSession['activityType'][];

export type ScheduleFilters = {
	search: string;
	type: string;
	audience: string;
	locationId: string;
	available: boolean;
};

export const NO_FILTERS: ScheduleFilters = {
	search: '',
	type: '',
	audience: '',
	locationId: '',
	available: false
};

/** Lit les filtres dans l'URL ; une valeur inconnue est ignorée. */
export function readFilters(params: Pick<URLSearchParams, 'get'>): ScheduleFilters {
	const type = params.get('type') ?? '';
	return {
		search: (params.get('q') ?? '').slice(0, 100),
		type: (ACTIVITY_TYPES as readonly string[]).includes(type) ? type : '',
		audience: params.get('audience') ?? '',
		locationId: params.get('location') ?? '',
		available: params.get('available') === '1'
	};
}

/** Écrit jour et filtres dans l'URL : seules les valeurs utiles y figurent. */
export function writeFilters(day: string | undefined, filters: ScheduleFilters): string {
	const params = new URLSearchParams();
	if (day) params.set('day', day);
	if (filters.search.trim()) params.set('q', filters.search.trim());
	if (filters.type) params.set('type', filters.type);
	if (filters.audience) params.set('audience', filters.audience);
	if (filters.locationId) params.set('location', filters.locationId);
	if (filters.available) params.set('available', '1');
	const query = params.toString();
	return query ? `?${query}` : '';
}

export function countFilters(filters: ScheduleFilters): number {
	return [
		filters.search.trim(),
		filters.type,
		filters.audience,
		filters.locationId,
		filters.available
	].filter(Boolean).length;
}

/** Minuscules sans accents : « Écrire » se trouve avec « ecrire ». */
export function fold(text: string): string {
	return text
		.normalize('NFD')
		.replace(/\p{Diacritic}/gu, '')
		.toLowerCase();
}

/** L'emplacement et tous ses sous-emplacements : filtrer « Étage » montre aussi ses salles. */
export function withDescendants(
	locations: readonly Pick<PublicLocation, 'id' | 'parentId'>[],
	id: string
): Set<string> {
	const ids = new Set([id]);
	let size = 0;
	while (size !== ids.size) {
		size = ids.size;
		for (const location of locations) {
			if (location.parentId && ids.has(location.parentId)) ids.add(location.id);
		}
	}
	return ids;
}

export function filterSessions(
	sessions: readonly PublicSession[],
	filters: ScheduleFilters,
	locations: readonly Pick<PublicLocation, 'id' | 'parentId'>[] = []
): PublicSession[] {
	const words = fold(filters.search).split(/\s+/).filter(Boolean);
	const places = filters.locationId ? withDescendants(locations, filters.locationId) : undefined;
	return sessions.filter((session) => {
		if (filters.type && session.activityType !== filters.type) return false;
		if (filters.audience && session.audience !== filters.audience) return false;
		if (places && !places.has(session.locationId)) return false;
		// Même règle que l'API : planifiée, d'entrée libre ou non complète.
		if (
			filters.available &&
			(session.status === 'cancelled' || (session.access === 'registration' && session.full))
		)
			return false;
		if (words.length > 0) {
			const text = fold([session.title, ...session.hosts].join(' '));
			if (!words.every((word) => text.includes(word))) return false;
		}
		return true;
	});
}

/** Publics cités dans le programme (champ libre), pour le filtre « Public ». */
export function audiencesOf(sessions: readonly PublicSession[]): string[] {
	const audiences = new Set(
		sessions.map((session) => session.audience?.trim() ?? '').filter(Boolean)
	);
	return [...audiences].sort((a, b) => a.localeCompare(b));
}
