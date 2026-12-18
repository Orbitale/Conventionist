import { invoke, isTauri } from '@tauri-apps/api/core';
import { ERROR_STATUS } from '#lib/backend/errors.ts';
import type {
	BackendErrorPayload,
	DeleteBlocker,
	ErrorCode,
	Instance,
	InstancesState,
	Violation
} from '#lib/types.ts';

export type AppTarget = 'tauri' | 'web' | 'demo';

export const APP_TARGET: AppTarget = __APP_TARGET__;

/**
 * The only error type `api_call` rejects with, whatever the backend. `message` is an i18n key when
 * the backend could provide one (`errors.not_found`, `validators.name_blank`...).
 */
export class ApiError extends Error {
	override name = 'ApiError';

	constructor(
		/** Backend codes, plus the client-side `network` and `payload_too_large` (HTTP 413). */
		readonly code: ErrorCode | 'network' | 'payload_too_large',
		message: string,
		readonly status: number,
		readonly violations: Violation[] = [],
		/** `conflict` of a `delete_*`: the children that still use the item (Q-23). */
		readonly blocking: DeleteBlocker[] = []
	) {
		super(message);
	}

	override toString(): string {
		return this.message;
	}

	/** Violations indexed by field, for forms (`is-invalid` + `invalid-feedback`). */
	fieldErrors(): Record<string, Violation[]> {
		const errors: Record<string, Violation[]> = {};
		for (const violation of this.violations) {
			(errors[violation.field] ??= []).push(violation);
		}
		return errors;
	}
}

function isErrorPayload(value: unknown): value is BackendErrorPayload {
	return (
		typeof value === 'object' &&
		value !== null &&
		typeof (value as { code?: unknown }).code === 'string' &&
		typeof (value as { message?: unknown }).message === 'string'
	);
}

/** Normalises a Rust rejection, a `BackendError` or an HTTP error body into an `ApiError`. */
export function toApiError(error: unknown, status?: number): ApiError {
	if (error instanceof ApiError) {
		return error;
	}
	if (isErrorPayload(error)) {
		return new ApiError(
			error.code,
			error.message,
			status ?? ERROR_STATUS[error.code] ?? 500,
			error.violations,
			error.blocking
		);
	}
	const message = error instanceof Error ? error.message : String(error);
	return new ApiError('internal', message, status ?? 500);
}

async function callWeb<T>(command: string, params: Record<string, unknown>): Promise<T> {
	let response: Response;
	try {
		response = await fetch(`/api/commands/${encodeURIComponent(command)}`, {
			method: 'POST',
			credentials: 'include',
			headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
			body: JSON.stringify(params)
		});
	} catch {
		throw new ApiError('network', 'errors.network', 0);
	}
	if (response.status === 413) {
		// adapter-node's BODY_SIZE_LIMIT answers before the endpoint runs (F-06).
		throw new ApiError('payload_too_large', 'errors.payload_too_large', 413);
	}
	const body: unknown = await response.json().catch(() => null);
	if (!response.ok) {
		const payload = (body as { error?: unknown } | null)?.error;
		throw isErrorPayload(payload)
			? toApiError(payload, response.status)
			: new ApiError('internal', 'errors.internal', response.status);
	}
	return body as T;
}

/** Tests pass a `target`; builds use their constant target, so Vite drops the other branches. */
const TESTING = import.meta.env.MODE === 'test';

/** A Rust rejection of an app command: `{ code, message }`, or a plain string from Tauri itself. */
function tauriError(error: unknown): ApiError {
	// A plain string comes from Tauri, refusing an argument of the wrong type before the command runs.
	return toApiError(typeof error === 'string' ? { code: 'invalid_params', message: error } : error);
}

/**
 * `remote_call` rejection (docs/INSTANCES.md §3): `{ code, message, violations?, blocking?, status }`
 * with the HTTP status of the remote server (`0` + `network` when it cannot be reached).
 */
function remoteError(error: unknown): ApiError {
	if (isErrorPayload(error)) {
		const status = (error as { status?: unknown }).status;
		return toApiError(error, typeof status === 'number' ? status : undefined);
	}
	return tauriError(error);
}

let instancesLoading: Promise<InstancesState | null> | undefined;

/**
 * Tauri target (docs/INSTANCES.md §5): the instances of the app (`list_instances`), loaded once
 * (`force` reloads them) before the first `api_call`, which needs the active one. Resolves to
 * `null` outside of the Tauri app, or when the app cannot list them (the commands then go to the
 * local backend, as before instances existed).
 */
export function loadInstancesState(force = false): Promise<InstancesState | null> {
	if (!(TESTING || __APP_TARGET__ === 'tauri') || !isTauri()) {
		return Promise.resolve(null);
	}
	if (force || !instancesLoading) {
		instancesLoading = invoke<InstancesState>('list_instances').catch(() => null);
	}
	return instancesLoading;
}

/** The active instance of the Tauri app, `null` when unknown. */
export async function activeInstance(): Promise<Instance | null> {
	const state = await loadInstancesState();
	return state?.instances.find((instance) => instance.id === state.active_id) ?? null;
}

let networkErrorListener: ((error: ApiError) => void) | null = null;

/** Called when the remote instance cannot be reached (`instances.svelte.ts` shows a link). */
export function onRemoteNetworkError(listener: ((error: ApiError) => void) | null): void {
	networkErrorListener = listener;
}

/**
 * Commands of the Tauri app itself (instances, docs/INSTANCES.md §2): always run by the app,
 * never sent to a remote instance, and not part of the shared command contract.
 */
export async function app_call<T = void>(
	command: string,
	params: Record<string, unknown> = {}
): Promise<T> {
	if (!(TESTING || __APP_TARGET__ === 'tauri') || !isTauri()) {
		throw new ApiError('internal', 'errors.wrong_backend', 500);
	}
	try {
		return await invoke<T>(command, params);
	} catch (error) {
		throw tauriError(error);
	}
}

/**
 * Single entry point of the UI to the backend (see `docs/COMMANDS.md` for the commands):
 * - `tauri`: Rust command through `invoke()` (local instance), or `invoke('remote_call')` that
 *   forwards it to the web server of the active remote instance (docs/INSTANCES.md §3);
 * - `web`: `POST /api/commands/{command}` (SvelteKit endpoint, session cookie);
 * - `demo`: TS commands running in the browser on sql.js.
 *
 * F-21: every branch is guarded by the build-time constant `__APP_TARGET__` (the `target`
 * argument only exists for the unit tests), so the tauri and web bundles do not ship the demo
 * backend, sql.js and the fixtures.
 */
export async function api_call<T = void>(
	command: string,
	params: Record<string, unknown> = {},
	target: AppTarget = APP_TARGET
): Promise<T> {
	if ((TESTING || __APP_TARGET__ === 'tauri') && target === 'tauri') {
		if (!isTauri()) {
			throw new ApiError('internal', 'errors.wrong_backend', 500);
		}
		if ((await activeInstance())?.kind === 'remote') {
			try {
				return await invoke<T>('remote_call', { command, params });
			} catch (error) {
				const apiError = remoteError(error);
				if (apiError.code === 'network') {
					networkErrorListener?.(apiError);
				}
				throw apiError;
			}
		}
		try {
			return await invoke<T>(command, params);
		} catch (error) {
			// Rust commands reject with `{ code, message }`.
			throw tauriError(error);
		}
	}
	if ((TESTING || __APP_TARGET__ === 'web') && target === 'web') {
		return callWeb<T>(command, params);
	}
	if ((TESTING || __APP_TARGET__ === 'demo') && target === 'demo') {
		const browserBackend = await import('#lib/backend/browser/index.ts');
		try {
			return await browserBackend.invoke<T>(command, params);
		} catch (error) {
			throw toApiError(error);
		}
	}
	throw new ApiError('internal', 'errors.wrong_backend', 500);
}
