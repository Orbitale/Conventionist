import { requireResetSession } from '#lib/components/auth/reset-session.ts';
import type { PageLoad } from './$types';

/**
 * AUTH-011: token-less reset form; the token is in the server-side reset session (SPEC D-5). The
 * Tauri app on a remote instance shows the address of this page on the instance's website.
 */
export const load: PageLoad = async ({ url }) => ({
	instanceSite: (await requireResetSession('en', url.pathname)) ?? null
});

/** Account page (D-4): never prerendered for the static targets (decided in the browser). */
export const prerender = false;
