/** Évènements à garder pour le hors ligne (FS HL-05) : non terminés, le plus proche d'abord. */
export function upcoming<T extends { startsAt: string; endsAt: string }>(
	events: readonly T[],
	now: number = Date.now()
): T[] {
	return events
		.filter(({ endsAt }) => Date.parse(endsAt) > now)
		.sort((a, b) => Date.parse(a.startsAt) - Date.parse(b.startsAt));
}
