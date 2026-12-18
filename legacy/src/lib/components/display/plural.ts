/**
 * Picks the variant of a Symfony "interval" message (`{0}none|{1}one|[2,Inf]{count} more`) for
 * `count`, as the legacy `trans` filter did. Messages without `|` are returned as-is.
 */
export function plural(message: string, count: number): string {
	if (!message.includes('|')) {
		return message;
	}
	const variants = message.split('|');
	for (const variant of variants) {
		const exact = /^\{(-?\d+)\}(.*)$/s.exec(variant);
		if (exact) {
			if (Number(exact[1]) === count) {
				return exact[2];
			}
			continue;
		}
		const range = /^([[\]])(-?\d+|-Inf),\s*(-?\d+|Inf)([[\]])(.*)$/s.exec(variant);
		if (range) {
			const low = range[2] === '-Inf' ? -Infinity : Number(range[2]);
			const high = range[3] === 'Inf' ? Infinity : Number(range[3]);
			const aboveLow = range[1] === '[' ? count >= low : count > low;
			const belowHigh = range[4] === ']' ? count <= high : count < high;
			if (aboveLow && belowHigh) {
				return range[5];
			}
		}
	}
	return variants[variants.length - 1].replace(/^(\{[^}]*\}|[[\]][^[\]]*[[\]])/, '');
}
