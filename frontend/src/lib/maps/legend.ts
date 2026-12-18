/**
 * Légende d'un plan (FS PLAN-09, PLAN-10) : UNE liste triée par numéro, avec le nom complet
 * (étage › salle › stand) et le type de chaque emplacement. La numérotation automatique suit déjà
 * la hiérarchie : aucun regroupement. Fonctions pures : la mise en page de la légende de l'export
 * PNG est calculée ici, sans canevas.
 */
export type LocationType = 'floor' | 'room' | 'booth';

export type LegendEntry = {
	/** Identifiant de l'élément de plan. */
	id: string;
	number: number;
	fullName: string;
	type: LocationType;
};

/** Entrées triées par numéro, puis par identifiant pour un ordre stable. */
export function sortLegend<T extends Pick<LegendEntry, 'id' | 'number'>>(
	entries: readonly T[]
): T[] {
	return [...entries].sort((a, b) => a.number - b.number || a.id.localeCompare(b.id));
}

/** Mesure la largeur d'un texte, en pixels, pour un corps donné. */
export type Measure = (text: string, fontPx: number, bold?: boolean) => number;

/** Mesure approchée (sans canevas) : 0,56 em par caractère, 0,6 em en gras. */
export const approximateMeasure: Measure = (text, fontPx, bold = false) =>
	text.length * fontPx * (bold ? 0.6 : 0.56);

/** Coupe un texte en lignes d'au plus `maxWidth`, aux espaces ; un mot trop long est coupé. */
export function wrapText(
	text: string,
	maxWidth: number,
	fontPx: number,
	measure: Measure
): string[] {
	const lines: string[] = [];
	let current = '';
	const push = (word: string) => {
		let rest = word;
		// Mot plus large que la colonne : on le coupe caractère par caractère.
		while (measure(rest, fontPx) > maxWidth && rest.length > 1) {
			let cut = rest.length - 1;
			while (cut > 1 && measure(rest.slice(0, cut), fontPx) > maxWidth) cut -= 1;
			lines.push(rest.slice(0, cut));
			rest = rest.slice(cut);
		}
		current = rest;
	};
	for (const word of text.split(/\s+/).filter(Boolean)) {
		if (current === '') {
			push(word);
			continue;
		}
		const candidate = `${current} ${word}`;
		if (measure(candidate, fontPx) <= maxWidth) current = candidate;
		else {
			lines.push(current);
			push(word);
		}
	}
	if (current !== '') lines.push(current);
	return lines.length > 0 ? lines : [''];
}

export type LegendLayoutOptions = {
	/** Hauteur disponible pour une colonne. */
	height: number;
	/** Largeur d'une colonne. */
	columnWidth: number;
	/** Espace entre deux colonnes. */
	columnGap: number;
	/** Corps du texte (≥ 33 px à l'export, FS PLAN-10). */
	fontPx: number;
	/** Largeur réservée à la pastille du numéro (jusqu'à 4 chiffres). */
	badgePx: number;
	measure?: Measure;
	/** Types d'emplacement traduits, écrits après le nom : « Hall › Stand A (stand) ». */
	types: Record<LocationType, string>;
};

export type LegendItem = {
	id: string;
	number: number;
	lines: string[];
	column: number;
	x: number;
	y: number;
	height: number;
	/** Abscisse du texte (après la pastille). */
	textX: number;
};

export type LegendLayout = {
	items: LegendItem[];
	columns: number;
	/** Largeur totale : colonnes et espaces entre elles. */
	width: number;
	/** Hauteur réellement occupée par la colonne la plus haute. */
	height: number;
	lineHeight: number;
};

/**
 * Place la légende en colonnes, dans l'ordre des numéros : pastille du numéro, puis nom complet et
 * type sur une ou plusieurs lignes. Une entrée n'est jamais coupée entre deux colonnes.
 */
export function layoutLegend(
	entries: readonly LegendEntry[],
	options: LegendLayoutOptions
): LegendLayout {
	const measure = options.measure ?? approximateMeasure;
	const lineHeight = Math.round(options.fontPx * 1.35);
	const entryGap = Math.round(options.fontPx * 0.4);
	const badgeGap = Math.round(options.fontPx * 0.45);
	const textWidth = Math.max(options.fontPx, options.columnWidth - options.badgePx - badgeGap);

	const items: LegendItem[] = [];
	let column = 0;
	let y = 0;
	let tallest = 0;

	for (const entry of sortLegend(entries)) {
		const text = `${entry.fullName} (${options.types[entry.type]})`;
		const lines = wrapText(text, textWidth, options.fontPx, measure);
		const height = lines.length * lineHeight;
		if (y > 0 && y + height > options.height) {
			column += 1;
			y = 0;
		}
		const x = column * (options.columnWidth + options.columnGap);
		items.push({
			id: entry.id,
			number: entry.number,
			lines,
			column,
			x,
			y,
			height,
			textX: x + options.badgePx + badgeGap
		});
		tallest = Math.max(tallest, y + height);
		y += height + entryGap;
	}

	const columns = items.length === 0 ? 0 : column + 1;
	return {
		items,
		columns,
		width: columns === 0 ? 0 : columns * options.columnWidth + (columns - 1) * options.columnGap,
		height: tallest,
		lineHeight
	};
}
