/** Phrases sur l'état des inscriptions d'une séance animée. */
import type { HostedSession } from '#lib/account/types.ts';

type Translate = (key: string, options?: { values: Record<string, string | number> }) => string;

export function registrationSummary(
	session: Pick<HostedSession, 'access' | 'capacity' | 'seatsTaken' | 'registrationsOpen'>,
	t: Translate
): string {
	if (session.access === 'free') return t('activities.session.free');
	const seats =
		typeof session.capacity === 'number'
			? t('activities.session.seats', {
					values: { taken: session.seatsTaken, capacity: session.capacity }
				})
			: t('activities.session.seatsUnlimited', { values: { taken: session.seatsTaken } });
	return `${seats} · ${t(
		session.registrationsOpen ? 'activities.session.open' : 'activities.session.closed'
	)}`;
}
