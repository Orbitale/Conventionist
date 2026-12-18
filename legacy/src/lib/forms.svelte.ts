import { ApiError } from '#lib/api.ts';
import type { Violation } from '#lib/types.ts';

/**
 * State of a form bound to a backend command: submitting flag, global error, and the
 * `validation_failed` violations indexed by field (displayed by the field components).
 *
 * ```ts
 * const form = new FormState();
 * const saved = await form.submit(() => api_call<Venue>('create_venue', { payload }));
 * if (saved) { toast(...); goto(...); }
 * ```
 */
export class FormState {
	submitting = $state(false);
	/** Error to display above the form (any failure, including validation). */
	error: unknown = $state(null);
	violations: Record<string, Violation[]> = $state({});
	/**
	 * The user changed something since the form was loaded or last saved: leaving the page asks
	 * for a confirmation (Q-19, `CrudForm`).
	 */
	dirty = $state(false);

	/** Violations of a field; several names can be given (`new_activity.name`, `name`). */
	errors(...fields: string[]): Violation[] {
		return fields.flatMap((field) => this.violations[field] ?? []);
	}

	/**
	 * Violations of fields the form does not display (e.g. BR-034 `scheduled_activity`), to show
	 * them in a global alert. A displayed name ending with `.` covers a nested list
	 * (`floors.` → `floors.0.rooms.1.name`). Empty messages (companion violations of BR-008/BR-009) are skipped.
	 */
	otherErrors(displayed: string[]): Violation[] {
		return Object.entries(this.violations)
			.filter(
				([field]) =>
					!displayed.some((name) => (name.endsWith('.') ? field.startsWith(name) : field === name))
			)
			.flatMap(([, violations]) => violations)
			.filter((violation) => violation.message.trim() !== '');
	}

	/** Shows violations found in the browser, as if the backend had returned them (Q-08). */
	fail(violations: Violation[]): void {
		this.error = new ApiError('validation_failed', 'errors.validation_failed', 422, violations);
		this.violations = (this.error as ApiError).fieldErrors();
	}

	reset(): void {
		this.error = null;
		this.violations = {};
	}

	/** Runs `action`; resolves to its result, or to `undefined` when it failed (state updated). */
	async submit<T>(action: () => Promise<T>): Promise<T | undefined> {
		if (this.submitting) {
			return undefined;
		}
		this.submitting = true;
		this.reset();
		try {
			const result = await action();
			this.dirty = false;
			return result;
		} catch (error) {
			this.error = error;
			if (error instanceof ApiError) {
				this.violations = error.fieldErrors();
			}
			return undefined;
		} finally {
			this.submitting = false;
		}
	}
}
