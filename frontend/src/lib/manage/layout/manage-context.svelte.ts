/**
 * Contexte de l'organisation : évènements proposés par le sélecteur d'évènement courant
 * (FS P-2 « l'évènement est le point d'entrée de l'organisation »).
 *
 * Le socle ne connaît pas l'API des évènements : le chantier F4 appelle `setManageEvents()` avec
 * les évènements que le compte gère (après les avoir lus), et le sélecteur apparaît.
 */
import { onAccountForgotten } from '#lib/session/personal-state.ts';

export type ManageEvent = { id: string; name: string };

const state = $state<{ events: ManageEvent[] }>({ events: [] });

onAccountForgotten(() => (state.events = []));

export const manageContext = {
	get events(): ManageEvent[] {
		return state.events;
	}
};

export function setManageEvents(events: ManageEvent[]): void {
	state.events = events;
}

/** Identifiant de l'évènement courant d'après le chemin (`/manage/events/{id}/…`), sinon `undefined`. */
export function currentEventId(path: string): string | undefined {
	return /^\/manage\/events\/([^/]+)/.exec(path)?.[1];
}
