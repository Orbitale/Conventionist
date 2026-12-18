import type { Violation } from '#lib/types.ts';

/** `aria-describedby` value pointing at the feedback rendered by `FieldFeedback.svelte`. */
export function describedBy(id: string, errors: Violation[], help?: string): string | undefined {
	const ids = [errors.length ? `${id}-errors` : null, help ? `${id}-help` : null].filter(Boolean);
	return ids.length ? ids.join(' ') : undefined;
}
