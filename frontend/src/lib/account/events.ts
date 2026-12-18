/** Évènements publics vus depuis « Mon espace ». */
import { api, NotFoundError } from '#lib/api/errors.ts';
import { getPublicEvent, listPublicEvents } from '#lib/api/generated/endpoints/event/event.ts';
import { allPages } from './pages.ts';
import type { PublicEvent, PublicEventSummary } from './types.ts';

export const upcomingEvents = (): Promise<PublicEventSummary[]> =>
	allPages<PublicEventSummary>((params) =>
		api(listPublicEvents({ ...params, period: 'upcoming' }))
	);

/** `undefined` si l'évènement n'est pas (ou plus) publié. */
export async function publicEventBySlug(slug: string): Promise<PublicEvent | undefined> {
	try {
		return await api(getPublicEvent(slug));
	} catch (error) {
		if (error instanceof NotFoundError) return undefined;
		throw error;
	}
}

/** Prochains évènements ouverts à une participation (`proposalsOpen`, `volunteerApplicationsOpen`). */
export async function openEvents(
	isOpen: (event: PublicEventSummary) => boolean
): Promise<PublicEventSummary[]> {
	return (await upcomingEvents()).filter((event) => !event.finished && isOpen(event));
}
