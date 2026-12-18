/**
 * Messages des erreurs du domaine « lieux » : un conflit 409 a sa traduction par code dans
 * `venues.json` (`venues.conflict.<code>`) ; le reste suit le socle (`errorText`).
 */
import { ConflictError } from '#lib/api/errors.ts';
import { translateOr } from '#lib/i18n/index.ts';
import { errorText, notify } from '#lib/ui/feedback.svelte.ts';

export function venueErrorText(error: unknown): string {
	const fallback = errorText(error);
	if (error instanceof ConflictError) return translateOr(`venues.conflict.${error.code}`, fallback);
	return fallback;
}

export function notifyVenueError(error: unknown): void {
	notify('error', venueErrorText(error));
}
