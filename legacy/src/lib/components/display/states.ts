import type { ScheduledActivityState } from '#lib/types.ts';

/** Port of `ScheduleActivityState::getColor()` / `getCssClass()` (BR-015) + calendar filter icons. */
export const STATE_STYLES: Record<
	ScheduledActivityState,
	{ color: string; badge: string; icon: string; short: string }
> = {
	created: {
		color: '#343a40',
		badge: 'text-bg-secondary',
		icon: 'fas fa-hourglass-half',
		short: 'labels.created'
	},
	pending_review: {
		color: '#ffc107',
		badge: 'text-bg-warning',
		icon: 'fas fa-clock',
		short: 'labels.pending_review'
	},
	rejected: {
		color: '#dc3545',
		badge: 'text-bg-danger',
		icon: 'fas fa-xmark',
		short: 'labels.rejected'
	},
	accepted: {
		color: '#198754',
		badge: 'text-bg-success',
		icon: 'fas fa-check',
		short: 'labels.accepted'
	}
};

/** Colour of empty time slots in the calendar (BR-045). */
export const EMPTY_SLOT_COLOR = '#000000';
