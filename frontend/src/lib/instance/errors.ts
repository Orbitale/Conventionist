/**
 * Messages des refus propres à l'instance : conflits 409 (`last_super_admin`…), refus 403 motivés
 * (`totp_setup_required`, `demo_locked`) et violations 422 dont le code n'a pas de traduction
 * commune. Tout le reste garde le message générique du socle (`errorText`).
 */
import { ConflictError, ForbiddenError, ValidationError, type Violation } from '#lib/api/errors.ts';
import { translate, translateOr } from '#lib/i18n/index.ts';
import { errorText } from '#lib/ui/feedback.svelte.ts';

/** Codes de conflit et de refus qui ont un message dans `instance.json` (`instance.errors.<code>`). */
export const INSTANCE_ERROR_CODES = [
	'own_account',
	'last_super_admin',
	'super_admin_requirements',
	'already_verified',
	'account_inactive',
	'totp_setup_required',
	'demo_locked'
] as const;

/** Codes de violation renvoyés par l'API → clé sous `instance.violation`. */
const VIOLATION_KEYS: Record<string, string> = {
	// Contraintes Symfony standard : leur code est un UUID fixe.
	'c1051bb4-d103-4f74-8988-acbcafc7fdc3': 'required', // NotBlank
	'ad32d13f-c3d4-423b-909a-857b961eb720': 'required', // NotNull
	'd94b19cc-114f-4f44-9cc4-4138e80a87b9': 'tooLong', // Length (max)
	'8e179f1b-97aa-4560-a02f-2a8b42e49df7': 'choice', // Choice
	'email.invalid': 'email',
	'name.too_long': 'nameTooLong',
	'name.forbidden_character': 'nameCharacter',
	'name.contains_url': 'nameUrl',
	'locale.unsupported': 'locale',
	'file.too_large': 'fileTooLarge',
	'file.unsupported_type': 'fileType',
	'file.dimensions_too_large': 'fileDimensions',
	'file.invalid_image': 'fileInvalid',
	'file.missing': 'required'
};

export function violationKey(code: string): string | undefined {
	const key = VIOLATION_KEYS[code];
	return key ? `instance.violation.${key}` : undefined;
}

export function instanceErrorKey(error: unknown): string | undefined {
	if (!(error instanceof ConflictError) && !(error instanceof ForbiddenError)) return undefined;
	return (INSTANCE_ERROR_CODES as readonly string[]).includes(error.code ?? '')
		? `instance.errors.${error.code}`
		: undefined;
}

/** Message traduit d'une erreur d'une page d'instance. */
export function instanceErrorText(error: unknown): string {
	// Envoi d'un fichier : une seule violation, sans champ de formulaire où l'afficher.
	const violation = error instanceof ValidationError ? error.violations[0] : undefined;
	const key = instanceErrorKey(error) ?? (violation && violationKey(violation.code));
	return key ? translateOr(key, errorText(error)) : errorText(error);
}

/**
 * Prépare une erreur pour un formulaire (`createForm`) : violations traduites ici.
 */
export function forForm(error: unknown): unknown {
	if (error instanceof ValidationError) {
		const violations: Violation[] = error.violations.map((violation) => {
			const key = violationKey(violation.code);
			// Code vidé : le formulaire affiche alors le message, déjà traduit.
			return key ? { ...violation, code: '', message: translate(key) } : violation;
		});
		return new ValidationError(error.status, { ...error.problem, violations });
	}
	return error;
}
