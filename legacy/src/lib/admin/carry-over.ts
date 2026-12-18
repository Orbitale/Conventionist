import {
	formDataToSubmittedData,
	getTypedFormData,
	type CrudOperation
} from '@orbitale/svelte-admin';

/**
 * QUIRKS-2 N-01 / REVIEW-SVELTEADMIN SA-01: switching the language of a back-office form keeps
 * what was typed. The dashboard of the other locale has its own crud and operation objects, so
 * SvelteAdmin's New/Edit operation loads its initial data again: the values typed in the form are
 * captured just before the switch (`captureFormValues`) and handed to the state provider of the
 * same page in the other locale (`carriedFormValues`, see `createProvider` of `crud-api.ts`).
 */
export interface CarriedValues {
	/** `<crud>/<operation>/<id>`: the page the values belong to (any locale). */
	key: string;
	values: Record<string, unknown>;
}

let carried: CarriedValues | null = null;

/** Key of a form page, independent from the locale. */
export function formPageKey(crud: string, operation: string, id: unknown): string {
	return `${crud}/${operation}/${typeof id === 'string' ? id : ''}`;
}

/** Typed values of the form inside `element` (`getTypedFormData` of SvelteAdmin). */
export function captureFormValues(
	key: string,
	element: HTMLElement,
	operation: CrudOperation
): void {
	const form = element.querySelector('form');
	if (!form) {
		return;
	}
	const values = getTypedFormData(operation, formDataToSubmittedData(new FormData(form)));
	// Unchecked checkboxes are absent from the form data: they are `false`, not "unchanged".
	for (const input of form.querySelectorAll<HTMLInputElement>('input[type="checkbox"][name]')) {
		if (!(input.name in values) && !input.disabled) {
			values[input.name] = false;
		}
	}
	carried = { key, values };
}

/** Values captured for this page (kept until `clearCarriedFormValues`: providers may run twice). */
export function carriedFormValues(key: string): Record<string, unknown> | null {
	return carried?.key === key ? carried.values : null;
}

/** Forgets the captured values (another page, a saved form). */
export function clearCarriedFormValues(exceptKey?: string): void {
	if (!exceptKey || carried?.key !== exceptKey) {
		carried = null;
	}
}
