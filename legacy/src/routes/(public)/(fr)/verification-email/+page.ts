import { emailLinkSite } from '#lib/components/auth/guard.ts';
import type { PageLoad } from './$types';

/**
 * Page of the verification e-mail link (D-4): web build; the Tauri app on a remote instance shows
 * the address of this page on the instance's website (docs/INSTANCES.md §4).
 */
export const load: PageLoad = async ({ url }) => ({
	instanceSite: await emailLinkSite(url.pathname)
});

/** Account page (D-4): never prerendered for the static targets (decided in the browser). */
export const prerender = false;
