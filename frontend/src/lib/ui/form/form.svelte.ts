/**
 * État d'un formulaire (FS P-4, A11Y-04, RT-04, HL-04).
 *
 *     const form = createForm({
 *       initial: { name: '', capacity: 10, version: 0 },
 *       submit: (values) => api(updateVenue(id, values)),
 *       onSuccess: () => notifySuccess($_('venues.saved'))
 *     });
 *
 * - les violations 422 de l'API sont rattachées aux champs par leur `propertyPath` ; celles qui ne
 *   correspondent à aucun champ affiché vont dans le récapitulatif ;
 * - le message d'une violation est traduit à partir de son CODE (`errors.violation.<code>`), avec
 *   le message du serveur en secours ;
 * - `stale_object` (409) : `stale` passe à vrai, la saisie est conservée, l'utilisateur recharge ;
 * - hors ligne : `submit()` ne tente rien (la couche réseau refuserait de toute façon) ;
 * - la saisie n'est jamais perdue après une erreur.
 */
import { tick } from 'svelte';
import { StaleObjectError, ValidationError, type Violation } from '#lib/api/errors.ts';
import { translate, translateOr } from '#lib/i18n/index.ts';
import { network } from '#lib/offline/network.svelte.ts';
import { errorText } from '../feedback.svelte.ts';

export type FormValues = Record<string, unknown>;

export type FieldRegistration = { label: string; id: string };

export type SummaryItem = {
	/** Nom du champ, ou `undefined` pour une erreur générale. */
	field: string | undefined;
	/** Libellé du champ, s'il est affiché. */
	label: string | undefined;
	/** Identifiant du contrôle à atteindre depuis le récapitulatif. */
	targetId: string | undefined;
	message: string;
};

export type FormOptions<T extends FormValues, R> = {
	initial: T;
	/** Envoie les valeurs ; lève une erreur de la couche réseau en cas d'échec. */
	submit: (values: T) => Promise<R>;
	/** Validation côté client, avant l'envoi : nom de champ → message traduit. */
	validate?: (values: T) => Record<string, string | undefined>;
	onSuccess?: (result: R, values: T) => void | Promise<void>;
};

export type FormController<T extends FormValues = FormValues> = {
	values: T;
	readonly submitting: boolean;
	/** Vrai si une valeur diffère de l'état initial (garde de modifications non enregistrées). */
	readonly dirty: boolean;
	/** L'objet a changé côté serveur depuis sa lecture (FS RT-04). */
	readonly stale: boolean;
	readonly summary: SummaryItem[];
	/** Nombre d'envois refusés : le récapitulatif reprend le focus à chaque incrément. */
	readonly failures: number;
	errorFor(field: string): string | undefined;
	registerField(name: string, registration: FieldRegistration): () => void;
	setErrors(errors: Record<string, string | undefined>, general?: string[]): void;
	clearErrors(): void;
	/** Remplace l'état initial (après chargement, ou après « Recharger » sur `stale_object`). */
	reset(values: T): void;
	submit(): Promise<boolean>;
};

function snapshot(values: unknown): string {
	return JSON.stringify(values);
}

/** `items[2].name` → `items` ; `address.city` → `address.city` puis `address` en repli. */
function fieldCandidates(propertyPath: string): string[] {
	const path = propertyPath.replace(/\[(\d+)\]/g, '.$1');
	const segments = path.split('.').filter(Boolean);
	const candidates: string[] = [];
	for (let length = segments.length; length > 0; length -= 1) {
		candidates.push(segments.slice(0, length).join('.'));
	}
	return candidates;
}

export function violationMessage(violation: Violation): string {
	const fallback = violation.message || translate('errors.violation.generic');
	return violation.code ? translateOr(`errors.violation.${violation.code}`, fallback) : fallback;
}

export function createForm<T extends FormValues, R = unknown>(
	options: FormOptions<T, R>
): FormController<T> {
	let values = $state<T>(structuredClone(options.initial));
	let initial = $state(snapshot(options.initial));
	let fieldErrors = $state<Record<string, string>>({});
	let generalErrors = $state<string[]>([]);
	let submitting = $state(false);
	let stale = $state(false);
	let failures = $state(0);
	const fields = $state<Record<string, FieldRegistration>>({});

	function applyViolations(violations: Violation[]): void {
		const errors: Record<string, string> = {};
		const general: string[] = [];
		for (const violation of violations) {
			const message = violationMessage(violation);
			const field = fieldCandidates(violation.propertyPath).find(
				(candidate) => candidate in fields || candidate in values
			);
			if (field && field in fields) {
				errors[field] = errors[field] ? `${errors[field]} ${message}` : message;
			} else {
				// Champ absent de l'écran : l'erreur reste visible, dans le récapitulatif.
				general.push(violation.propertyPath ? `${violation.propertyPath} : ${message}` : message);
			}
		}
		fieldErrors = errors;
		generalErrors = general;
	}

	async function fail(): Promise<void> {
		failures += 1;
		await tick();
	}

	const controller: FormController<T> = {
		get values() {
			return values;
		},
		set values(next: T) {
			values = next;
		},
		get submitting() {
			return submitting;
		},
		get dirty() {
			return snapshot(values) !== initial;
		},
		get stale() {
			return stale;
		},
		get failures() {
			return failures;
		},
		get summary() {
			const items: SummaryItem[] = Object.entries(fieldErrors).map(([field, message]) => ({
				field,
				label: fields[field]?.label,
				targetId: fields[field]?.id,
				message
			}));
			for (const message of generalErrors) {
				items.push({ field: undefined, label: undefined, targetId: undefined, message });
			}
			return items;
		},
		errorFor(field) {
			return fieldErrors[field];
		},
		registerField(name, registration) {
			fields[name] = registration;
			return () => {
				delete fields[name];
			};
		},
		setErrors(errors, general = []) {
			const cleaned: Record<string, string> = {};
			for (const [field, message] of Object.entries(errors)) {
				if (message) cleaned[field] = message;
			}
			fieldErrors = cleaned;
			generalErrors = general;
		},
		clearErrors() {
			fieldErrors = {};
			generalErrors = [];
		},
		reset(next) {
			values = structuredClone($state.snapshot(next) as T);
			initial = snapshot(next);
			fieldErrors = {};
			generalErrors = [];
			stale = false;
		},
		async submit() {
			if (submitting) return false;
			if (!network.online) {
				controller.setErrors({}, [translate('errors.offlineWrite')]);
				await fail();
				return false;
			}

			const current = $state.snapshot(values) as T;
			const clientErrors = options.validate?.(current) ?? {};
			if (Object.values(clientErrors).some(Boolean)) {
				controller.setErrors(clientErrors);
				await fail();
				return false;
			}

			submitting = true;
			controller.clearErrors();
			try {
				const result = await options.submit(current);
				initial = snapshot(current);
				stale = false;
				await options.onSuccess?.(result, current);
				return true;
			} catch (error) {
				if (error instanceof ValidationError) {
					applyViolations(error.violations);
					if (error.violations.length === 0) generalErrors = [errorText(error)];
				} else if (error instanceof StaleObjectError) {
					stale = true;
					generalErrors = [errorText(error)];
				} else {
					generalErrors = [errorText(error)];
				}
				await fail();
				return false;
			} finally {
				submitting = false;
			}
		}
	};

	return controller;
}
