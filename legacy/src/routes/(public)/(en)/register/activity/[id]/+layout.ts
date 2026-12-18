import { loadOr404 } from '#lib/components/public/preload.ts';
import type { PublicScheduledActivityPage } from '#lib/types.ts';
import type { LayoutLoad } from './$types';

/** Q-04: an unknown item renders the 404 page (status 404) instead of a "not found" message. */
export const load: LayoutLoad = async ({ params }) => ({
	initial: await loadOr404<PublicScheduledActivityPage>('get_public_scheduled_activity', {
		scheduledActivityId: params.id
	})
});

// The id comes from runtime data: not prerendered (static targets serve the SPA fallback, which
// shows the loading state, then the data or an error). See `src/routes/+layout.ts`.
export const prerender = false;
