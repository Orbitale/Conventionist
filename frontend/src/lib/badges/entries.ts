/** Listes de badges : lecture d'un collage, couleurs lisibles, rapport d'import. Fonctions pures. */
import { LIMITS } from '#lib/ui/form/limits.ts';
import type { BadgeEntryInput } from '#lib/api/generated/model/index.ts';

/** Bornes de l'API (BADGE-03, BADGE-06). */
export const PER_GENERATION = 500;
export const MAX_PASTED = 2000;
export const TEXT_LENGTH = LIMITS.name;

/**
 * Un badge par ligne : « Nom » ou « Nom ; ligne secondaire » (point-virgule ou tabulation, comme
 * une copie depuis un tableur). Lignes vides ignorées.
 */
export function parsePasted(text: string): BadgeEntryInput[] {
	return text
		.split(/\r\n|\n|\r/)
		.map((line) => {
			const [name = '', ...rest] = line.split(/[;\t]/).map((cell) => cell.trim());
			return { name, secondaryLine: rest.filter(Boolean).join(' ') || null };
		})
		.filter(({ name, secondaryLine }) => name !== '' || secondaryLine !== null);
}

export type PasteProblem = { line: number; code: 'name.blank' | 'text.too_long' };

/** Première ligne refusée d'un collage, numérotée parmi les lignes non vides. */
export function pasteProblem(entries: readonly BadgeEntryInput[]): PasteProblem | undefined {
	for (const [index, { name, secondaryLine }] of entries.entries()) {
		if (name === '') return { line: index + 1, code: 'name.blank' };
		if (name.length > TEXT_LENGTH || (secondaryLine?.length ?? 0) > TEXT_LENGTH) {
			return { line: index + 1, code: 'text.too_long' };
		}
	}
	return undefined;
}

/** Luminance relative (WCAG 2.2). */
function luminance(color: string): number {
	const [red = 0, green = 0, blue = 0] = [1, 3, 5].map((start) => {
		const channel = Number.parseInt(color.slice(start, start + 2), 16) / 255;
		return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
	});
	return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

/** Texte noir ou blanc, le plus contrasté sur `color`. */
export const readableOn = (color: string): '#000000' | '#ffffff' => {
	const value = luminance(color);
	return (value + 0.05) / 0.05 >= 1.05 / (value + 0.05) ? '#000000' : '#ffffff';
};

export type LineError = { line: number; column: string | undefined; code: string };

/** Erreurs d'un import, par ligne du fichier (BADGE-03). Les autres violations sont ignorées. */
export function lineErrors(
	violations: ReadonlyArray<{ propertyPath: string; message: string; code: string }>
): LineError[] {
	return violations.flatMap(({ propertyPath, message, code }) => {
		const match = /^file\.lines\[(\d+)\](?:\.(\w+))?$/.exec(propertyPath);
		return match ? [{ line: Number(match[1]), column: match[2], code: message || code }] : [];
	});
}
