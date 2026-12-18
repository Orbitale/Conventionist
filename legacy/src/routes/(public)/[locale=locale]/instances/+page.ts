import { error } from '@sveltejs/kit';
import { hasInstances, loadInstances } from '#lib/instances.svelte.ts';

/** docs/INSTANCES.md §5: the instances page only exists in the Tauri app (404 elsewhere). */
export async function load(): Promise<void> {
	if (!hasInstances()) {
		error(404, 'Not found');
	}
	// Fresh state: `logged_in` changes when the user logs in or out of a remote instance.
	await loadInstances(true);
}

/** Decided in the browser (SPA fallback), like the account pages. */
export const prerender = false;
