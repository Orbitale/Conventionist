/** Ce qu'on peut suggérer pour un évènement : créneaux proposables et emplacements du lieu. */
import { api, NotFoundError, UnauthorizedError } from '#lib/api/errors.ts';
import {
	listProposableLocations,
	listProposableSlots,
	listPublicProposableSlots
} from '#lib/api/generated/endpoints/proposal/proposal.ts';
import { listPublicEventLocations } from '#lib/api/generated/endpoints/schedule/schedule.ts';
import type { ProposableSlot, PublicEvent, PublicLocation } from '#lib/account/types.ts';
import { collection } from '#lib/ui/list/hydra.ts';

export type LocationOption = { id: string; name: string };
export type ProposalOffer = { slots: ProposableSlot[]; locations: LocationOption[] };

async function orEmpty<T>(work: Promise<unknown>): Promise<T[]> {
	try {
		return collection<T>(await work).member;
	} catch (error) {
		// Programme non publié, propositions closes, visiteur sans compte : rien à proposer.
		if (error instanceof NotFoundError || error instanceof UnauthorizedError) return [];
		throw error;
	}
}

/** Emplacements actifs du lieu, complétés par ceux des créneaux proposables. */
export function locationOptions(
	locations: readonly Pick<PublicLocation, 'id' | 'fullName'>[],
	slots: readonly ProposableSlot[]
): LocationOption[] {
	const options = new Map(locations.map(({ id, fullName }) => [id, fullName]));
	for (const { locationId, locationFullName } of slots) {
		if (!options.has(locationId)) options.set(locationId, locationFullName);
	}
	return [...options].map(([id, name]) => ({ id, name }));
}

/**
 * Sans compte, les créneaux ne sont publics qu'avec le programme (EVT-14) : avant, seule une
 * personne connectée les voit.
 */
function proposableSlots(event: PublicEvent, connected: boolean): Promise<unknown> {
	if (connected) return api(listProposableSlots(event.id));
	return event.schedulePublished && event.proposalsOpen
		? api(listPublicProposableSlots(event.slug))
		: Promise.resolve({ member: [] });
}

/**
 * Emplacements actifs du lieu (PROP-02) : une personne connectée les voit dès l'ouverture des
 * propositions, un visiteur seulement avec le programme.
 */
function proposableLocations(event: PublicEvent, connected: boolean): Promise<unknown> {
	if (connected) return api(listProposableLocations(event.id));
	return event.schedulePublished
		? api(listPublicEventLocations(event.slug))
		: Promise.resolve({ member: [] });
}

export async function loadOffer(event: PublicEvent, connected: boolean): Promise<ProposalOffer> {
	const [slots, locations] = await Promise.all([
		orEmpty<ProposableSlot>(proposableSlots(event, connected)),
		orEmpty<Pick<PublicLocation, 'id' | 'fullName'>>(proposableLocations(event, connected))
	]);
	return { slots, locations: locationOptions(locations, slots) };
}
