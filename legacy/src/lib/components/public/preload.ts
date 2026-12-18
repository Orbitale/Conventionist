import { error } from '@sveltejs/kit';
import { browser } from '$app/env';
import { api_call, ApiError } from '#lib/api.ts';

/**
 * Universal `load` of a public page showing one item (event, time slot, scheduled activity):
 * an unknown item renders the 404 page with a 404 status (`error(404)`, Q-04) instead of a "not
 * found" message inside a successful page. Resolves to the data, handed to the page component;
 * `null` during the server render (the browser decides) or on another error (the page shows it).
 */
export async function loadOr404<T>(
	command: string,
	params: Record<string, unknown>
): Promise<T | null> {
	if (!browser) {
		return null;
	}
	try {
		return await api_call<T>(command, params);
	} catch (e) {
		if (e instanceof ApiError && e.code === 'not_found') {
			error(404, 'Not found');
		}
		return null;
	}
}
