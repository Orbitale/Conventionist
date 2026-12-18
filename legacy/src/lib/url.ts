import { building } from '$app/env';
import { page } from '$app/state';

/**
 * Query string of the current page, safe while prerendering: SvelteKit forbids reading
 * `url.search` then (static targets prerender the pages, see `src/routes/+layout.ts`), so the
 * prerendered HTML is rendered without query; the browser renders it again with the real one when
 * the app hydrates.
 */
export function currentSearch(): string {
	return building ? '' : page.url.search;
}

/** One query parameter of the current page (`null` while prerendering), see `currentSearch`. */
export function queryParam(name: string): string | null {
	return building ? null : page.url.searchParams.get(name);
}
