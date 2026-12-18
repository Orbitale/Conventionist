/**
 * Test double of `$app/state` + `goto` of `$app/navigation` for components whose state lives in
 * the URL (CrudTable, Q-15): a reactive `page` whose `url` changes when `goto` is called, like the
 * real router.
 *
 * ```ts
 * vi.mock('$app/state', async () => ({ page: (await import('#lib/components/testing/app-state.svelte.ts')).page }));
 * vi.mock('$app/navigation', async () => ({ goto: (await import('#lib/components/testing/app-state.svelte.ts')).goto }));
 * ```
 */
import { vi } from 'vitest';

export const page: { url: URL; state: Record<string, unknown>; params: Record<string, string> } =
	$state({
		url: new URL('http://localhost/fr/admin/things'),
		state: {},
		params: {}
	});

/** Points the fake router at `href` (a popstate navigation, a link...). */
export function setUrl(href: string): void {
	page.url = new URL(href, page.url);
}

export const goto = vi.fn(async (href: string | URL) => {
	setUrl(String(href));
});
