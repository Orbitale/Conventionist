/** `<title>` of a page from its parts, most specific first (Q-05). */
export function documentTitle(parts: (string | null | undefined)[]): string {
	return parts
		.map((part) => part?.trim())
		.filter((part): part is string => !!part)
		.join(' · ');
}
