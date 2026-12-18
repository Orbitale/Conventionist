/**
 * Évènement courant, partagé par toutes les pages de `/manage/events/{id}/…` : lu UNE fois par la
 * mise en page (`EventLayout`), repris par `useEvent()` dans les pages et composants enfants.
 *
 *     const workspace = useEvent();
 *     workspace.event.timezone;        // évènement complet (gestionnaires seulement)
 *     workspace.set(await api(…));     // après une écriture qui rend l'évènement
 */
import { getContext, setContext } from 'svelte';
import type { EventContextJsonld, EventForManagerJsonld } from '#lib/api/generated/model/index.ts';

export type EventWorkspace = {
	readonly id: string;
	/** Nom, dates, fuseau, état et rôles du compte : lisible par un responsable d'équipe. */
	readonly summary: EventContextJsonld;
	/** Évènement complet. Lève si le compte n'en est pas gestionnaire (garder par `EventPage`). */
	readonly event: EventForManagerJsonld;
	readonly manager: boolean;
	/** Responsable d'une équipe bénévole de cet évènement. */
	readonly teamLead: boolean;
	/** Évènement archivé : lecture seule (FS EVT-11). */
	readonly readonly: boolean;
	set(event: EventForManagerJsonld): void;
	reload(): Promise<void>;
};

const KEY = Symbol('event-workspace');

export function provideEvent(workspace: EventWorkspace): EventWorkspace {
	return setContext(KEY, workspace);
}

export function useEvent(): EventWorkspace {
	const workspace = getContext<EventWorkspace | undefined>(KEY);
	if (!workspace) throw new Error('useEvent() s’utilise sous /manage/events/{id} (EventLayout).');
	return workspace;
}
