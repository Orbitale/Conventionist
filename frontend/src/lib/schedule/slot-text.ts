/** Mise en mots d'un créneau : la même description sur la frise, dans la liste et dans les refus. */
import type {
	SlotSessionJsonld,
	TimeSlotForManagerJsonld
} from '#lib/api/generated/model/index.ts';
import { translate } from '#lib/i18n/index.ts';
import { fullName, type LocationLike } from '#lib/venues/tree.ts';
import type { GridItem, GridTone } from './ScheduleGrid.svelte';

export function gaugeText(session: { seatsTaken: number; capacity?: number | null }): string {
	return session.capacity === null || session.capacity === undefined
		? translate('schedule.gauge.unlimited', { count: session.seatsTaken })
		: translate('schedule.gauge.limited', {
				taken: session.seatsTaken,
				capacity: session.capacity
			});
}

/** « Accès libre » ou « Inscriptions ouvertes — 12 / 30 places ». */
export function accessText(session: SlotSessionJsonld): string {
	if (session.access === 'free') return translate('schedule.access.free');
	const state = translate(
		session.registrationsOpen ? 'schedule.access.open' : 'schedule.access.closed'
	);
	return `${state} — ${gaugeText(session)}`;
}

export const toneOf = (slot: TimeSlotForManagerJsonld): GridTone =>
	!slot.session ? 'empty' : slot.session.visible ? 'filled' : 'hidden';

export function slotItem(slot: TimeSlotForManagerJsonld, editable: boolean): GridItem {
	const { session } = slot;
	const details = session
		? [
				session.visible ? '' : translate('schedule.slot.hidden'),
				session.hosts.join(', '),
				accessText(session)
			]
		: [slot.proposable ? translate('schedule.slot.proposable') : ''];
	return {
		id: slot.id,
		locationId: slot.locationId,
		startsAt: slot.startsAt,
		endsAt: slot.endsAt,
		title: session?.title ?? translate('schedule.slot.empty'),
		detail: details.filter(Boolean).join(' · '),
		tone: toneOf(slot),
		editable
	};
}

/** Nom complet d'un emplacement ; repli explicite s'il est inconnu (désactivé, supprimé). */
export function locationName(nodes: readonly LocationLike[], id: string): string {
	const node = nodes.find((candidate) => candidate.id === id);
	return node ? fullName(nodes, node) : translate('schedule.slot.unknownLocation');
}
