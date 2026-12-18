import { accountsOnly } from '#lib/components/auth/guard.ts';

/** Account pages exist where the backend has accounts (D-4, docs/INSTANCES.md §5). */
export async function load(): Promise<void> {
	await accountsOnly();
}

/** Account page (D-4): never prerendered for the static targets (decided in the browser). */
export const prerender = false;
