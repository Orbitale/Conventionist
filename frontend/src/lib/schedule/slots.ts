/** Lectures et formes communes des créneaux du programme. */
import { api, NotFoundError, OfflineError } from '#lib/api/errors.ts';
import { getTimeSlot, listEventTimeSlots } from '#lib/api/generated/endpoints/schedule/schedule.ts';
import type { TimeSlotForManagerJsonld } from '#lib/api/generated/model/index.ts';
import { collection } from '#lib/ui/list/hydra.ts';
import { dayOf } from './days.ts';

export async function fetchSlots(
	eventId: string,
	day: string,
	filter: { state?: 'empty' | 'filled'; locationId?: string } = {}
): Promise<TimeSlotForManagerJsonld[]> {
	return collection<TimeSlotForManagerJsonld>(
		await api(listEventTimeSlots(eventId, { day, ...filter }))
	).member;
}

/** Un créneau de CET évènement (l'identifiant vient de l'URL). */
export async function fetchSlot(
	eventId: string,
	slotId: string
): Promise<TimeSlotForManagerJsonld> {
	const slot = await api(getTimeSlot(slotId));
	if (slot.eventId !== eventId) throw new NotFoundError(404, {});
	return slot;
}

/**
 * Un créneau et ceux de son jour. Hors ligne, seul le programme jour par jour est gardé : le
 * créneau s'y retrouve par le jour de l'URL (`hint`).
 */
export async function findSlot(
	eventId: string,
	slotId: string,
	timeZone: string,
	hint: string | null
): Promise<{ slot: TimeSlotForManagerJsonld; day: string; siblings: TimeSlotForManagerJsonld[] }> {
	try {
		const slot = await fetchSlot(eventId, slotId);
		const day = dayOf(slot.startsAt, timeZone);
		return { slot, day, siblings: await fetchSlots(eventId, day) };
	} catch (error) {
		if (!(error instanceof OfflineError) || !hint) throw error;
		const siblings = await fetchSlots(eventId, hint);
		const slot = siblings.find(({ id }) => id === slotId);
		if (!slot) throw error;
		return { slot, day: hint, siblings };
	}
}

export type SlotValues = {
	locationId: string;
	startsAt: string;
	endsAt: string;
	exclusive: boolean;
	proposable: boolean;
	equipment: string;
	version: number;
};

export const slotValues = (slot: TimeSlotForManagerJsonld): SlotValues => ({
	locationId: slot.locationId,
	startsAt: slot.startsAt,
	endsAt: slot.endsAt,
	exclusive: slot.exclusive,
	proposable: slot.proposable,
	equipment: slot.equipment ?? '',
	version: slot.version
});
