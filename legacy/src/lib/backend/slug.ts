/**
 * Port of Gedmo `Slug(fields: [name])` (BR-005): lowercase ASCII, accents removed, every run of
 * other characters → `-`, trimmed of dashes; an empty result becomes `n-a` (Gedmo's default).
 */
export function slugify(text: string): string {
	const slug = text
		.normalize('NFKD')
		.replace(/[̀-ͯ]/g, '')
		.replace(/æ/gi, 'ae')
		.replace(/œ/gi, 'oe')
		.replace(/ß/g, 'ss')
		.toLowerCase()
		.replace(/[^a-z0-9]+/g, '-')
		.replace(/^-+|-+$/g, '');
	return slug === '' ? 'n-a' : slug.slice(0, 240).replace(/-+$/, '');
}

/** First of `base`, `base-1`, `base-2`... for which `exists` is false (Gedmo unique slugs). */
export async function uniqueSlug(
	base: string,
	exists: (slug: string) => Promise<boolean>
): Promise<string> {
	let candidate = base;
	for (let i = 1; await exists(candidate); i++) {
		candidate = `${base}-${i}`;
	}
	return candidate;
}
