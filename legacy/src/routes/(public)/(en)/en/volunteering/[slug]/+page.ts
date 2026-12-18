import { loadOr404 } from '#lib/components/public/preload.ts';
import type { VolunteerRegistrationPage } from '#lib/types.ts';
import type { PageLoad } from './$types';

/** Q-04: an unknown or unpublished event renders the 404 page (docs/VOLUNTEERS.md C.4). */
export const load: PageLoad = async ({ params }) => ({
	initial: await loadOr404<VolunteerRegistrationPage>('get_volunteer_registration', {
		slug: params.slug
	})
});

// The slug comes from runtime data: not prerendered (SPA fallback). See `src/routes/+layout.ts`.
export const prerender = false;
