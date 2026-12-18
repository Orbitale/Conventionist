import { formatDateTimeRange } from '#lib/utils/format.ts';

/**
 * BR-050 (TimeSlot / ScheduledActivity `__toString`): `"<booth> (<period>)"`, the period in the
 * shared date-time format (Q-36, the legacy "⏲ … ➡ …" emoji format is gone).
 */
export function slotLabel(
	slot: { booth_label: string; starts_at: string; ends_at: string },
	locale: string
): string {
	return `${slot.booth_label} (${formatDateTimeRange(slot.starts_at, slot.ends_at, locale)})`;
}

/** Last two parts of a BR-050 booth label (`"<room> - <booth>"`), for narrow screens (Q-18). */
export function shortBoothLabel(label: string): string {
	return label.split(' - ').slice(-2).join(' - ');
}
