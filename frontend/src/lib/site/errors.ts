/**
 * Refus de l'API expliqués à une personne qui n'est pas technicienne (FS INS-02, INS-10, BEN-03) :
 * conflits 409 et refus 403 par code (`public.conflict.<code>`), violations 422 par code
 * (`public.violation.<clé>`). Le reste garde le message du socle.
 */
import {
	BadRequestError,
	ConflictError,
	ForbiddenError,
	NotFoundError,
	ValidationError,
	type Violation
} from '#lib/api/errors.ts';
import { translate, translateOr } from '#lib/i18n/index.ts';
import { errorText } from '#lib/ui/feedback.svelte.ts';

const VIOLATIONS: Record<string, string> = {
	// Contraintes Symfony standard : leur code est un UUID fixe.
	'c1051bb4-d103-4f74-8988-acbcafc7fdc3': 'required', // NotBlank
	'ad32d13f-c3d4-423b-909a-857b961eb720': 'required', // NotNull
	'd94b19cc-114f-4f44-9cc4-4138e80a87b9': 'tooLong', // Length
	'bd79c0ab-ddba-46cc-a703-a7a4b08de310': 'email', // Email
	'party_size.too_large': 'partyTooLarge',
	'companions.too_many': 'companionsTooMany',
	'name.forbidden': 'nameForbidden',
	'name.contains_url': 'nameForbidden',
	'name.forbidden_character': 'nameForbidden',
	'email.required': 'emailRequired',
	'email.invalid': 'email',
	'email.demo_domain': 'emailDemo',
	'phone.invalid': 'phone',
	'range.invalid': 'rangeInvalid',
	'range.too_long': 'rangeTooLong',
	'range.required': 'rangeRequired',
	'range.past': 'rangePast',
	'wish.duplicate': 'wishDuplicate',
	'post.unknown': 'postUnknown',
	'shift.unknown': 'shiftUnknown'
};

/** Violations dont le code est un UUID partagé : le message porte le vrai code métier. */
function violationKey(violation: Violation): string | undefined {
	return VIOLATIONS[violation.message] ?? VIOLATIONS[violation.code];
}

function numbers(data: unknown): Record<string, number> {
	const values: Record<string, number> = {
		seatsLeft: 0,
		maxRegistrations: 0,
		maxConcurrentSeats: 0,
		limit: 0
	};
	if (typeof data === 'object' && data !== null) {
		for (const [key, value] of Object.entries(data)) {
			if (typeof value === 'number') values[key] = value;
		}
	}
	return values;
}

/** Message traduit d'un refus. */
export function publicErrorText(error: unknown): string {
	const fallback = errorText(error);
	if (error instanceof ConflictError)
		return translateOr(`public.conflict.${error.code}`, fallback, numbers(error.data));
	if (error instanceof ForbiddenError)
		return translateOr(`public.conflict.${error.code}`, fallback);
	if (error instanceof BadRequestError && error.code === 'invalid_token')
		return translate('public.link.invalid');
	return fallback;
}

/** Prépare une erreur pour `createForm` : tout message y est déjà traduit. */
export function forForm(error: unknown): unknown {
	if (error instanceof ValidationError) {
		const violations = error.violations.map((violation) => {
			const key = violationKey(violation);
			return key
				? { ...violation, code: '', message: translate(`public.violation.${key}`) }
				: violation;
		});
		return new ValidationError(error.status, { ...error.problem, violations });
	}
	const refused =
		error instanceof ConflictError ||
		error instanceof ForbiddenError ||
		error instanceof BadRequestError ||
		error instanceof NotFoundError;
	if (!refused) return error;
	return new ValidationError(422, {
		violations: [{ propertyPath: '', code: '', message: publicErrorText(error) }]
	});
}

/** Exécute une écriture de formulaire avec des erreurs traduites. */
export async function submitting<T>(work: Promise<T>): Promise<T> {
	try {
		return await work;
	} catch (error) {
		throw forForm(error);
	}
}

/** Identifiant de l'objet existant cité par un conflit `code`, pour y mener la personne. */
export function conflictId(error: unknown, code: string, key: string): string | undefined {
	if (!(error instanceof ConflictError) || error.code !== code) return undefined;
	const id = (error.data as Record<string, unknown> | null | undefined)?.[key];
	return typeof id === 'string' ? id : undefined;
}
