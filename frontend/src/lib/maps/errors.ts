/**
 * Messages des erreurs du domaine « lieux et plans » : les conflits 409 ont une traduction par
 * code dans `maps.json` (`maps.conflict.<code>`) ; le reste suit le socle (`errorText`).
 */
import { ConflictError, StaleObjectError } from '#lib/api/errors.ts';
import { translateOr } from '#lib/i18n/index.ts';
import { errorText, notify } from '#lib/ui/feedback.svelte.ts';

export function mapErrorText(error: unknown): string {
	const fallback = errorText(error);
	if (error instanceof StaleObjectError) return translateOr('maps.conflict.stale_object', fallback);
	if (error instanceof ConflictError) return translateOr(`maps.conflict.${error.code}`, fallback);
	return fallback;
}

export function notifyMapError(error: unknown): void {
	notify('error', mapErrorText(error));
}
