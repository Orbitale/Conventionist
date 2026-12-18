/** Évènement courant, lu une fois par la mise en page `/e/{slug}` et partagé avec ses pages. */
import { createContext } from 'svelte';
import type { PublicEvent } from './types.ts';

export type EventContext = { readonly event: PublicEvent };

export const [getEventContext, setEventContext] = createContext<EventContext>();
