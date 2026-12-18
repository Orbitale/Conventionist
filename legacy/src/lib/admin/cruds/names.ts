/**
 * QUIRKS-2 N-03: names listed by a batch confirmation, at most `max`, then one "and N more" line.
 */
export function listedNames(
	ids: readonly string[],
	nameOf: (id: string) => string,
	more: (count: number) => string,
	max = 10
): string[] {
	const shown = ids.length > max ? ids.slice(0, max - 1) : ids;
	const names = shown.map((id) => nameOf(id));
	if (ids.length > shown.length) {
		names.push(more(ids.length - shown.length));
	}
	return names;
}
