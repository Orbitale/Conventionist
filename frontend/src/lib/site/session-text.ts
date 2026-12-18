/** Textes d'une séance, partagés entre l'affichage et les noms accessibles (FS PUB-03). */
import { durationLabel, timeRange } from './format.ts';
import { crossesMidnight, durationMinutes, sessionState } from './schedule.ts';
import type { PublicSession } from './types.ts';

type Translate = (key: string, options?: { values: Record<string, string | number> }) => string;

/** « 7 places restantes », « Complet », « Entrée libre », « Annulée »… */
export function stateText(session: PublicSession, now: Date, t: Translate): string {
	const state = sessionState(session, now);
	if (state !== 'open') return t(`site.state.${state}`);
	return typeof session.seatsLeft === 'number'
		? t('site.state.seatsLeft', { values: { count: session.seatsLeft } })
		: t('site.state.open');
}

export function typeText(session: Pick<PublicSession, 'activityType'>, t: Translate): string {
	return t(`site.types.${session.activityType}`);
}

/** « 22:00–01:00 le lendemain ». */
export function hoursText(session: PublicSession, timeZone: string, t: Translate): string {
	const range = timeRange(session, timeZone);
	return crossesMidnight(session, timeZone)
		? t('site.session.nextDay', { values: { range } })
		: range;
}

export function durationText(session: PublicSession): string {
	return durationLabel(durationMinutes(session));
}

/** Nom accessible complet : « 14:00–18:00, Titre, type, lieu, places ». */
export function sessionName(
	session: PublicSession,
	timeZone: string,
	now: Date,
	t: Translate
): string {
	return [
		hoursText(session, timeZone, t),
		session.title,
		typeText(session, t),
		session.locationFullName,
		stateText(session, now, t)
	].join(', ');
}
