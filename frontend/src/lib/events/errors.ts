/**
 * Messages des refus du domaine « évènements » (évènement, programme, propositions, inscriptions) :
 * un conflit 409 a sa traduction par code sous `events.conflict.<code>`, une violation 422 sous
 * `events.violation.<code>` (les points du code deviennent des tirets bas). Le reste suit le socle.
 */
import { ApiError, ConflictError, StaleObjectError, ValidationError } from '#lib/api/errors.ts';
import { translateOr } from '#lib/i18n/index.ts';
import { errorText, notify } from '#lib/ui/feedback.svelte.ts';

/** Contraintes Symfony standard : leur code est un UUID fixe. */
const SYMFONY_CODES: Record<string, string> = {
	'c1051bb4-d103-4f74-8988-acbcafc7fdc3': 'required', // NotBlank
	'ad32d13f-c3d4-423b-909a-857b961eb720': 'required', // NotNull
	'd94b19cc-114f-4f44-9cc4-4138e80a87b9': 'too_long', // Length (max)
	'8e179f1b-97aa-4560-a02f-2a8b42e49df7': 'choice', // Choice
	'bd79c0ab-ddba-46cc-a703-a7a4b08de310': 'email_invalid', // Email
	'57c2f299-1154-4870-89bb-ef3b1f5ad229': 'url_invalid', // Url
	'5ce113e6-5e64-4ea2-90fe-d2233956db13': 'timezone_invalid', // Timezone
	'8a5d387f-0716-46b4-844b-67367faf435a': 'url_invalid',
	'45863c26-88dc-41ba-bf53-c73bd1f7e90d': 'timezone_invalid',
	'04b91c99-a946-4221-afc5-e65ebac401eb': 'out_of_range', // Range (min et max)
	'2d28afcb-e32e-45fb-a815-01c431a86a69': 'out_of_range',
	'76454e69-502c-46c5-9643-f447d837c4d5': 'out_of_range',
	'756b1212-697c-468d-a9ad-50dd783bb169': 'too_many' // Count (max)
};

const toKey = (code: string) => code.replaceAll('.', '_');
const isStableCode = (text: string) => /^[a-z_]+(\.[a-z_]+)*$/.test(text);

/** Message traduit d'une violation, ou `undefined` si aucun code connu n'a de traduction. */
export function violationText(code: string, message: string): string | undefined {
	const candidates = [
		isStableCode(code) ? toKey(code) : SYMFONY_CODES[code],
		// Une contrainte `Regex` porte un UUID en code et le code stable en message.
		isStableCode(message) ? toKey(message) : undefined
	];
	// Le message stable est plus précis que « valeur refusée par l'expression ».
	for (const key of candidates.reverse()) {
		const text = key ? translateOr(`events.violation.${key}`, '') : '';
		if (text !== '') return text;
	}
	return undefined;
}

/** Valeurs scalaires du corps d'un refus, utilisables dans la traduction (`{seatsTaken}`…). */
function scalars(error: ApiError): Record<string, string | number> {
	return Object.fromEntries(
		Object.entries(error.problem).filter(
			(entry): entry is [string, string | number] =>
				typeof entry[1] === 'string' || typeof entry[1] === 'number'
		)
	);
}

/** Précisions en liste d'un refus : ce qui bloque et combien, ce qui manque, postes concernés. */
function details(error: ConflictError): string[] {
	const list = (field: string): unknown[] => {
		const value = error.problem[field];
		return Array.isArray(value) ? value : [];
	};
	const record = (value: unknown) => (value ?? {}) as Record<string, unknown>;
	switch (error.code) {
		case 'has_dependents':
			return list('blockers').map((blocker) => {
				const { code, count, label } = record(blocker);
				return translateOr(`events.blocked.${String(code)}`, String(label ?? ''), {
					count: typeof count === 'number' ? count : 1
				});
			});
		case 'checklist_incomplete':
			return list('missing').map((code) => translateOr(`events.checklist.${String(code)}`, ''));
		case 'assignment_overlap':
			return list('shifts').map((shift) => String(record(shift).postName ?? ''));
		default:
			return [];
	}
}

export function eventErrorText(error: unknown): string {
	const fallback = errorText(error);
	if (error instanceof ConflictError && !(error instanceof StaleObjectError)) {
		const text = translateOr(`events.conflict.${error.code}`, fallback, scalars(error));
		return [text, details(error).filter(Boolean).join(' ; ')].filter(Boolean).join(' ');
	}
	if (error instanceof ValidationError) {
		const texts = error.violations.map(({ code, message }) => violationText(code, message));
		const known = texts.filter((text): text is string => text !== undefined);
		if (known.length > 0) return known.join(' ');
	}
	return fallback;
}

export const notifyEventError = (error: unknown): void => notify('error', eventErrorText(error));

export const conflictCode = (error: unknown): string | undefined =>
	error instanceof ConflictError ? error.code : undefined;

/** Donnée numérique d'un refus (`seatsTaken`, `registrationCount`…), 0 à défaut. */
export function conflictNumber(error: unknown, field: string): number {
	const value = error instanceof ConflictError ? error.problem[field] : undefined;
	return typeof value === 'number' ? value : 0;
}

/**
 * Prépare une erreur pour `createForm` : violations traduites ici, et conflit métier rendu comme
 * erreur générale du formulaire (récapitulatif focalisé) avec son message précis.
 */
export function forForm(error: unknown): unknown {
	if (error instanceof ValidationError) {
		const violations = error.violations.map((violation) => {
			const text = violationText(violation.code, violation.message);
			return text ? { ...violation, code: '', message: text } : violation;
		});
		return new ValidationError(error.status, { ...error.problem, violations });
	}
	if (error instanceof ConflictError && !(error instanceof StaleObjectError)) {
		return new ValidationError(422, {
			violations: [{ propertyPath: '', code: '', message: eventErrorText(error) }]
		});
	}
	return error;
}

/** Exécute l'envoi d'un formulaire et prépare ses erreurs. */
export async function submitting<T>(send: () => Promise<T>): Promise<T> {
	try {
		return await send();
	} catch (error) {
		throw forForm(error);
	}
}
