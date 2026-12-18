/** Lectures et calculs de la gestion des inscriptions (FS INS-08, INS-12). */
import { api } from '#lib/api/errors.ts';
import { listEventRegistrations } from '#lib/api/generated/endpoints/registration/registration.ts';
import { listEventSessions } from '#lib/api/generated/endpoints/schedule/schedule.ts';
import type {
	RegistrationForManagerJsonld,
	SessionForManagerJsonld
} from '#lib/api/generated/model/index.ts';
import { fetchAll } from '#lib/events/api.ts';

export type Registration = RegistrationForManagerJsonld;

export const fetchSessions = (eventId: string, day?: string) =>
	fetchAll<SessionForManagerJsonld>((range) =>
		api(listEventSessions(eventId, { ...range, status: 'planned', ...(day ? { day } : {}) }))
	);

export const fetchRegistrations = (eventId: string, sessionId?: string) =>
	fetchAll<Registration>((range) =>
		api(listEventRegistrations(eventId, { ...range, ...(sessionId ? { sessionId } : {}) }))
	);

/** Occupe une place : confirmée, ou à confirmer (retenue quelques minutes, INS-02). */
export const isActive = (registration: Pick<Registration, 'status'>): boolean =>
	registration.status === 'confirmed' || registration.status === 'pending';

export type Attendance = { registrations: number; seats: number; present: number };

/** Totaux d'une séance : inscriptions, personnes attendues, personnes pointées. */
export function attendance(
	registrations: ReadonlyArray<Pick<Registration, 'status' | 'partySize' | 'attended'>>
): Attendance {
	const active = registrations.filter(isActive);
	const seats = (list: typeof active) => list.reduce((sum, { partySize }) => sum + partySize, 0);
	return {
		registrations: active.length,
		seats: seats(active),
		present: seats(active.filter(({ attended }) => attended))
	};
}

/** Part de la jauge occupée, de 0 à 100 ; `undefined` : jauge illimitée. */
export function fillRate(session: {
	seatsTaken: number;
	capacity?: number | null;
}): number | undefined {
	const { capacity, seatsTaken } = session;
	if (capacity === null || capacity === undefined) return undefined;
	return capacity === 0 ? 100 : Math.min(100, Math.round((seatsTaken / capacity) * 100));
}

/** Séances dont les inscriptions peuvent être ouvertes en une fois (PROG-06). */
export const openable = (sessions: readonly SessionForManagerJsonld[]): SessionForManagerJsonld[] =>
	sessions.filter((session) => session.access === 'registration' && !session.registrationsOpen);
