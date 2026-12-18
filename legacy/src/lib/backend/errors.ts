import type { BackendErrorPayload, DeleteBlocker, ErrorCode, Violation } from '#lib/types.ts';

/**
 * Error thrown by the TS commands. Serialised as `{ code, message, violations? }`, exactly like
 * the Rust backend's rejections, so that `api_call` handles the three backends the same way.
 */
export class BackendError extends Error {
	override name = 'BackendError';

	constructor(
		readonly code: ErrorCode,
		message: string = `errors.${code}`,
		readonly violations?: Violation[],
		/** `delete_*` conflicts: the children that block the deletion (Q-23). */
		readonly blocking?: DeleteBlocker[]
	) {
		super(message);
	}

	toJSON(): BackendErrorPayload {
		const payload: BackendErrorPayload = { code: this.code, message: this.message };
		if (this.violations) {
			payload.violations = this.violations;
		}
		if (this.blocking) {
			payload.blocking = this.blocking;
		}
		return payload;
	}

	/** Pages display errors with `String(error)`: like Tauri's rejections, it gives the bare message. */
	override toString(): string {
		return this.message;
	}
}

/** HTTP status of each error code (web endpoint, and `ApiError.status` for the other targets). */
export const ERROR_STATUS: Record<ErrorCode, number> = {
	invalid_params: 400,
	unauthenticated: 401,
	forbidden: 403,
	not_found: 404,
	unknown_command: 404,
	conflict: 409,
	already_registered: 409,
	validation_failed: 422,
	too_many_requests: 429,
	internal: 500
};

export const notFound = (message?: string) => new BackendError('not_found', message);
export const forbidden = (message?: string) => new BackendError('forbidden', message);
export const unauthenticated = () => new BackendError('unauthenticated');
export const conflict = (message?: string) => new BackendError('conflict', message);
/**
 * `conflict` `errors.delete_has_dependents` naming the children that block a `delete_*` (Q-23).
 * Only the kinds with a non-zero count are listed, in the given order.
 */
export function hasDependents(blocking: DeleteBlocker[]): BackendError {
	return new BackendError(
		'conflict',
		'errors.delete_has_dependents',
		undefined,
		blocking.filter((blocker) => blocker.count > 0)
	);
}
export const invalidParams = (message: string) => new BackendError('invalid_params', message);
export const validationFailed = (violations: Violation[]) =>
	new BackendError('validation_failed', 'errors.validation_failed', violations);

export function isBackendErrorPayload(value: unknown): value is BackendErrorPayload {
	return (
		typeof value === 'object' &&
		value !== null &&
		typeof (value as { code?: unknown }).code === 'string' &&
		typeof (value as { message?: unknown }).message === 'string'
	);
}

/**
 * SQLite constraint failures that the commands did not anticipate become `conflict` errors
 * (e.g. deleting a venue that still has floors: legacy Doctrine relations have no ON DELETE).
 * Anything else is an internal error whose details must not leak to clients.
 */
export function toBackendError(error: unknown): BackendError {
	if (error instanceof BackendError) {
		return error;
	}
	const message = error instanceof Error ? error.message : String(error);
	if (/FOREIGN KEY constraint failed/i.test(message)) {
		return conflict('errors.delete_has_dependents');
	}
	if (/UNIQUE constraint failed/i.test(message)) {
		return conflict();
	}
	return new BackendError('internal');
}
