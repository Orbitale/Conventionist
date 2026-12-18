/**
 * Numéros des éléments d'un plan, côté client (FS PLAN-06, PLAN-08, PLAN-09).
 *
 * Le SERVEUR fait foi : il attribue le numéro à la création, refuse tout doublon (`number_taken`)
 * et porte seul l'algorithme de renumérotation (PLAN-07). Ces fonctions ne servent qu'au contrôle
 * immédiat de la saisie et à l'ordre d'affichage.
 */
export const MIN_NUMBER = 1;
export const MAX_NUMBER = 9999;

export type Numbered = { id: string; number: number };

/** Plus petit numéro libre (FS PLAN-06) : celui que le serveur donnera au prochain élément. */
export function smallestFreeNumber(elements: readonly Pick<Numbered, 'number'>[]): number {
	const taken = new Set(elements.map((element) => element.number));
	let candidate = MIN_NUMBER;
	while (taken.has(candidate)) candidate += 1;
	return candidate;
}

/** Élément qui porte déjà ce numéro, autre que `exceptId`. */
export function numberOwner<T extends Numbered>(
	elements: readonly T[],
	number: number,
	exceptId?: string
): T | undefined {
	return elements.find((element) => element.number === number && element.id !== exceptId);
}

export type NumberCheck =
	| { status: 'ok'; number: number }
	| { status: 'unchanged'; number: number }
	| { status: 'invalid' }
	| { status: 'out_of_range' }
	| { status: 'taken'; number: number; ownerId: string };

/** Contrôle immédiat d'un numéro saisi à la main (FS PLAN-08 : entier de 1 à 9999, sans doublon). */
export function checkNumber(
	raw: string | number | null | undefined,
	elements: readonly Numbered[],
	elementId: string
): NumberCheck {
	const text = typeof raw === 'number' ? String(raw) : (raw ?? '').trim();
	if (!/^\d+$/.test(text)) return { status: 'invalid' };
	const number = Number(text);
	if (number < MIN_NUMBER || number > MAX_NUMBER) return { status: 'out_of_range' };
	const current = elements.find((element) => element.id === elementId);
	if (current?.number === number) return { status: 'unchanged', number };
	const owner = numberOwner(elements, number, elementId);
	if (owner) return { status: 'taken', number, ownerId: owner.id };
	return { status: 'ok', number };
}

/** Numéros portés par plusieurs éléments (ne doit jamais arriver : contrôle d'affichage). */
export function duplicateNumbers(elements: readonly Pick<Numbered, 'number'>[]): number[] {
	const seen = new Set<number>();
	const duplicates = new Set<number>();
	for (const { number } of elements) {
		if (seen.has(number)) duplicates.add(number);
		seen.add(number);
	}
	return [...duplicates].sort((a, b) => a - b);
}

/** Ordre de la légende : par numéro, puis par identifiant pour un ordre stable. */
export function byNumber<T extends Numbered>(elements: readonly T[]): T[] {
	return [...elements].sort((a, b) => a.number - b.number || a.id.localeCompare(b.id));
}
