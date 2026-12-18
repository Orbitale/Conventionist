/**
 * Refus de l'API expliqués dans « Mon espace » : conflits 409 et refus 403 par code
 * (`account.conflict.<code>`), violations 422 (`account.violation.<clé>`). Le reste garde le
 * message du socle.
 */
import {
	BadRequestError,
	ConflictError,
	ForbiddenError,
	NotFoundError,
	StaleObjectError,
	ValidationError,
	type Violation
} from '#lib/api/errors.ts';
import { translate, translateOr } from '#lib/i18n/index.ts';
import { errorText, notify } from '#lib/ui/feedback.svelte.ts';

export const VIOLATIONS: Record<string, string> = {
	// Contraintes Symfony standard : leur code est un UUID fixe.
	'c1051bb4-d103-4f74-8988-acbcafc7fdc3': 'required', // NotBlank
	'ad32d13f-c3d4-423b-909a-857b961eb720': 'required', // NotNull
	'd94b19cc-114f-4f44-9cc4-4138e80a87b9': 'tooLong', // Length (max)
	'bd79c0ab-ddba-46cc-a703-a7a4b08de310': 'email', // Email
	'8e179f1b-97aa-4560-a02f-2a8b42e49df7': 'choice', // Choice
	'04b91c99-a946-4221-afc5-e65ebac401eb': 'range', // Range
	'2d28afcb-e32e-45fb-a815-01c431a86a69': 'range', // Range (trop grand)
	'76454e69-502c-46c5-9643-f447d837c4d5': 'range', // Range (trop petit)
	'ea4e51d1-3342-48bd-87f1-9e672cd90cad': 'range', // GreaterThanOrEqual
	'30fbb013-d015-4232-8b3b-8f3be97a7e14': 'range', // LessThanOrEqual
	'756b1212-697c-468d-a9ad-50dd783bb169': 'tooMany', // Count (max)
	'name.blank': 'required',
	'name.forbidden': 'name',
	'name.forbidden_character': 'name',
	'name.contains_url': 'name',
	'name.too_long': 'tooLong',
	'email.required': 'required',
	'email.invalid': 'email',
	'email.demo_domain': 'emailDemo',
	'locale.unsupported': 'choice',
	'password.too_short': 'passwordShort',
	'password.too_long': 'passwordLong',
	'password.too_weak': 'passwordWeak',
	'password.compromised': 'passwordCompromised',
	invalid_totp: 'totp',
	'phone.invalid': 'phone',
	'party_size.too_large': 'partyTooLarge',
	'companions.too_many': 'companionsTooMany',
	'range.invalid': 'rangeInvalid',
	'range.too_long': 'rangeTooLong',
	'range.required': 'rangeRequired',
	'range.past': 'rangePast',
	'suggestion.range_required': 'rangeRequired',
	'slot.outside_event': 'outsideEvent',
	'time_slot.unknown': 'slotUnknown',
	'location.unknown': 'locationUnknown',
	'activity.unknown': 'activityUnknown',
	'activity.not_proposable': 'activityNotProposable',
	'wish.duplicate': 'wishDuplicate',
	'post.unknown': 'postUnknown',
	'shift.unknown': 'shiftUnknown'
};

/** Le code métier est parfois porté par le message (contrainte Symfony partagée). */
export function violationKey(violation: Pick<Violation, 'code' | 'message'>): string | undefined {
	const key = VIOLATIONS[violation.message] ?? VIOLATIONS[violation.code];
	return key ? `account.violation.${key}` : undefined;
}

function numbers(data: unknown): Record<string, number> {
	const values: Record<string, number> = { seatsLeft: 0, limit: 0, maxConcurrentSeats: 0 };
	if (typeof data === 'object' && data !== null) {
		for (const [key, value] of Object.entries(data)) {
			if (typeof value === 'number') values[key] = value;
		}
	}
	return values;
}

/** Message traduit d'une erreur d'une page de « Mon espace ». */
export function accountErrorText(error: unknown): string {
	const fallback = errorText(error);
	if (error instanceof StaleObjectError) return fallback;
	if (error instanceof ConflictError) {
		return translateOr(`account.conflict.${error.code}`, fallback, numbers(error.data));
	}
	if (error instanceof ForbiddenError && !error.reauthenticationRequired) {
		return translateOr(`account.conflict.${error.code}`, fallback);
	}
	if (error instanceof BadRequestError && error.code === 'invalid_token') {
		return translate('account.link.invalid');
	}
	if (error instanceof ValidationError) {
		const messages = error.violations.flatMap((violation) => {
			const key = violationKey(violation);
			return key ? [translate(key)] : [];
		});
		return messages.length > 0 ? [...new Set(messages)].join(' ') : fallback;
	}
	return fallback;
}

/** La personne a fermé la fenêtre de confirmation du mot de passe : rien à signaler. */
export function isReauthenticationCancelled(error: unknown): boolean {
	return error instanceof ForbiddenError && error.reauthenticationRequired;
}

export function notifyAccountError(error: unknown): void {
	if (!isReauthenticationCancelled(error)) notify('error', accountErrorText(error));
}

/** Prépare une erreur pour `createForm` : tout message y est déjà traduit. */
export function forForm(error: unknown): unknown {
	if (error instanceof ValidationError) {
		const violations = error.violations.map((violation) => {
			const key = violationKey(violation);
			// Code vidé : le formulaire affiche alors le message, déjà traduit.
			return key ? { ...violation, code: '', message: translate(key) } : violation;
		});
		return new ValidationError(error.status, { ...error.problem, violations });
	}
	const refused =
		error instanceof ConflictError ||
		error instanceof ForbiddenError ||
		error instanceof BadRequestError ||
		error instanceof NotFoundError;
	if (!refused || error instanceof StaleObjectError) return error;
	return new ValidationError(422, {
		violations: [{ propertyPath: '', code: '', message: accountErrorText(error) }]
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
