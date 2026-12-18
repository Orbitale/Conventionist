/**
 * Heures d'un évènement (FS RT-01, ARCHITECTURE §3.2).
 *
 * Toutes les heures d'un évènement sont saisies et affichées dans SON fuseau, quel que soit celui
 * de l'appareil ; elles s'échangent avec l'API en ISO 8601 avec le décalage du fuseau de
 * l'évènement (`2027-03-28T01:30:00+01:00`). Une heure locale inexistante (passage à l'heure
 * d'été) est refusée ; une heure ambiguë (heure répétée) demande de choisir l'occurrence.
 *
 * Fonctions pures, sans dépendance : `Intl` fait foi pour les règles de fuseau.
 */
const MINUTE = 60_000;

export type LocalDateTime = {
	year: number;
	month: number;
	day: number;
	hour: number;
	minute: number;
};

export type ZonedResolution =
	| { kind: 'ok'; iso: string }
	/** L'heure n'existe pas ce jour-là dans ce fuseau (saut de l'heure d'été). */
	| { kind: 'nonexistent' }
	/** L'heure existe deux fois : `options` dans l'ordre chronologique. */
	| { kind: 'ambiguous'; options: [string, string] };

const formatters = new Map<string, Intl.DateTimeFormat>();

function partsFormatter(timeZone: string): Intl.DateTimeFormat {
	let formatter = formatters.get(timeZone);
	if (!formatter) {
		formatter = new Intl.DateTimeFormat('en-US', {
			timeZone,
			hourCycle: 'h23',
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
			second: '2-digit'
		});
		formatters.set(timeZone, formatter);
	}
	return formatter;
}

/** Vrai si `timeZone` est un identifiant IANA connu de l'appareil. */
export function isValidTimeZone(timeZone: string): boolean {
	try {
		partsFormatter(timeZone);
		return true;
	} catch {
		return false;
	}
}

/** Date et heure « au mur » d'un instant dans un fuseau. */
export function toZonedParts(instant: Date, timeZone: string): LocalDateTime {
	const parts: Record<string, number> = {};
	for (const part of partsFormatter(timeZone).formatToParts(instant)) {
		if (part.type !== 'literal') parts[part.type] = Number(part.value);
	}
	return {
		year: parts.year ?? 0,
		month: parts.month ?? 1,
		day: parts.day ?? 1,
		hour: parts.hour ?? 0,
		minute: parts.minute ?? 0
	};
}

/** Décalage du fuseau à cet instant, en minutes à l'est de UTC (Paris en hiver : 60). */
export function offsetMinutes(instant: Date, timeZone: string): number {
	const local = toZonedParts(instant, timeZone);
	const asUtc = Date.UTC(local.year, local.month - 1, local.day, local.hour, local.minute);
	const truncated = Math.floor(instant.getTime() / MINUTE) * MINUTE;
	return Math.round((asUtc - truncated) / MINUTE);
}

const pad = (value: number, length = 2) => String(value).padStart(length, '0');

function formatOffset(minutes: number): string {
	const sign = minutes < 0 ? '-' : '+';
	const absolute = Math.abs(minutes);
	return `${sign}${pad(Math.floor(absolute / 60))}:${pad(absolute % 60)}`;
}

/** Instant → ISO 8601 avec le décalage du fuseau de l'évènement (format d'échange de l'API). */
export function toEventIso(instant: Date, timeZone: string): string {
	const local = toZonedParts(instant, timeZone);
	const seconds = pad(instant.getUTCSeconds());
	return (
		`${pad(local.year, 4)}-${pad(local.month)}-${pad(local.day)}` +
		`T${pad(local.hour)}:${pad(local.minute)}:${seconds}` +
		formatOffset(offsetMinutes(instant, timeZone))
	);
}

/** Lit la valeur d'un champ `datetime-local` (`AAAA-MM-JJTHH:MM`). */
export function parseLocalInput(value: string): LocalDateTime | undefined {
	const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(value);
	if (!match) return undefined;
	const [year, month, day, hour, minute] = match.slice(1).map(Number) as [
		number,
		number,
		number,
		number,
		number
	];
	const check = new Date(Date.UTC(year, month - 1, day, hour, minute));
	const valid =
		check.getUTCFullYear() === year &&
		check.getUTCMonth() === month - 1 &&
		check.getUTCDate() === day &&
		hour < 24 &&
		minute < 60;
	return valid ? { year, month, day, hour, minute } : undefined;
}

/** Valeur d'un champ `datetime-local` pour un instant, dans le fuseau de l'évènement. */
export function toLocalInput(iso: string, timeZone: string): string {
	const instant = new Date(iso);
	if (iso === '' || Number.isNaN(instant.getTime())) return '';
	const local = toZonedParts(instant, timeZone);
	return `${pad(local.year, 4)}-${pad(local.month)}-${pad(local.day)}T${pad(local.hour)}:${pad(local.minute)}`;
}

/**
 * Heure locale de l'évènement → instant. Pour chaque décalage en vigueur autour de cette date, on
 * vérifie que l'instant obtenu redonne bien ce décalage : 0 solution = heure inexistante,
 * 2 solutions = heure ambiguë.
 */
export function resolveZoned(local: LocalDateTime, timeZone: string): ZonedResolution {
	const asUtc = Date.UTC(local.year, local.month - 1, local.day, local.hour, local.minute);
	const window = 18 * 60 * MINUTE;
	const offsets = new Set([
		offsetMinutes(new Date(asUtc - window), timeZone),
		offsetMinutes(new Date(asUtc + window), timeZone)
	]);

	const instants: number[] = [];
	for (const offset of offsets) {
		const candidate = asUtc - offset * MINUTE;
		if (offsetMinutes(new Date(candidate), timeZone) === offset) instants.push(candidate);
	}
	instants.sort((a, b) => a - b);

	const [first, second] = instants;
	if (first === undefined) return { kind: 'nonexistent' };
	if (second === undefined) return { kind: 'ok', iso: toEventIso(new Date(first), timeZone) };
	return {
		kind: 'ambiguous',
		options: [toEventIso(new Date(first), timeZone), toEventIso(new Date(second), timeZone)]
	};
}

/**
 * Les deux occurrences de l'heure au mur d'un instant, si elle est répétée ce jour-là ; sinon
 * `undefined`. Permet de montrer le choix même quand la valeur vient d'ailleurs que du clavier.
 */
export function occurrencesOf(iso: string, timeZone: string): [string, string] | undefined {
	const local = parseLocalInput(toLocalInput(iso, timeZone));
	const resolution = local && resolveZoned(local, timeZone);
	return resolution?.kind === 'ambiguous' ? resolution.options : undefined;
}

/** Fuseau de l'appareil : s'il diffère de celui de l'évènement, les pages le rappellent. */
export function deviceTimeZone(): string {
	return Intl.DateTimeFormat().resolvedOptions().timeZone;
}

/** Décalage d'un ISO avec décalage, tel qu'écrit (`+02:00`), pour distinguer deux occurrences. */
export function isoOffsetLabel(iso: string): string {
	const match = /([+-]\d{2}:\d{2}|Z)$/.exec(iso);
	if (!match) return '';
	return match[1] === 'Z' ? 'UTC' : `UTC${match[1]}`;
}
