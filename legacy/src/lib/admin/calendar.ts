import {
	SCHEDULED_ACTIVITY_STATES,
	type CalendarEntry,
	type CalendarResource,
	type ScheduledActivityState
} from '#lib/types.ts';

/**
 * Calendar helpers, port of `assets/admin/displayCalendar.js` and of the `filter_state` parsing of
 * `CalendarController` (BR-044).
 */

/**
 * `?filter_state[]=a&filter_state[]=b` or `?filter_state=a,b` → states; values trimmed, unknown
 * values ignored (OQ-033), default = the 4 states.
 */
export function parseStates(search: Pick<URLSearchParams, 'getAll'>): ScheduledActivityState[] {
	const raw = [...search.getAll('filter_state[]'), ...search.getAll('filter_state')]
		.flatMap((value) => value.split(','))
		.map((value) => value.trim());
	if (raw.length === 0) {
		return [...SCHEDULED_ACTIVITY_STATES];
	}
	return SCHEDULED_ACTIVITY_STATES.filter((state) => raw.includes(state));
}

/** Query string of a state filter (empty for the default "all states"). */
export function statesQuery(states: readonly ScheduledActivityState[]): string {
	if (states.length === SCHEDULED_ACTIVITY_STATES.length) {
		return '';
	}
	return `?filter_state=${SCHEDULED_ACTIVITY_STATES.filter((s) => states.includes(s)).join(',')}`;
}

/** Ids of the temporary slots created by selection (legacy `{generated-...}`). */
export const GENERATED_PREFIX = '{generated-';

export function isGeneratedId(id: string | number): boolean {
	return String(id).startsWith(GENERATED_PREFIX);
}

let counter = 0;
export function generatedId(): string {
	counter++;
	return `${GENERATED_PREFIX}${Date.now()}-${counter}}`;
}

/** Class of the free time slots of the calendar (QUIRKS-2 N-06: outlined, theme colours). */
export const FREE_SLOT_CLASS = 'conventionist-free-slot';

/**
 * Entries of `get_calendar_data` → event-calendar inputs (local wall-clock dates, OQ-011). Free
 * time slots (`empty_slot`) get `freeLabel` as title and the `FREE_SLOT_CLASS` style instead of
 * the backend's black colour (N-06: an unlabeled black bar, invisible in dark mode).
 */
export function toCalendarEvents(entries: CalendarEntry[], freeLabel = '') {
	return entries.map((entry) => {
		const free = entry.extendedProps.type === 'empty_slot';
		return {
			id: entry.id,
			resourceIds: [entry.resourceId],
			title: free && !entry.title ? freeLabel : entry.title,
			start: entry.start,
			end: entry.end,
			...(free ? { classNames: [FREE_SLOT_CLASS] } : { color: entry.color }),
			extendedProps: { ...entry.extendedProps }
		};
	});
}

/** What the calendar showed before it was re-created (QUIRKS-2 N-05): day and scroll positions. */
export interface CalendarViewState {
	/** Shown day, `YYYY-MM-DD`. */
	date: string;
	scrollLeft: number;
	scrollTop: number;
	/** Scroll position of the window. */
	pageY: number;
}

/**
 * Day to open a re-created calendar on: the day shown before (N-05) when it is still within the
 * event, else the first day of the event.
 */
export function restoredDate(
	previous: Pick<CalendarViewState, 'date'> | null | undefined,
	startsAt: string,
	endsAt: string
): string {
	const first = startsAt.slice(0, 10);
	const last = endsAt.slice(0, 10);
	const date = previous?.date;
	return date && /^\d{4}-\d{2}-\d{2}$/.test(date) && date >= first && date <= last ? date : first;
}

/** What a click on a calendar event opens (ADM-016..ADM-019). */
export type CalendarSelection =
	| {
			kind: 'activity';
			id: string;
			title: string;
			start: Date;
			end: Date;
			canBeValidated: boolean;
	  }
	| { kind: 'empty_slot'; id: string; start: Date; end: Date }
	| { kind: 'new_slot'; id: string; boothId: string; start: Date; end: Date };

export function selectionOf(event: {
	id: string | number;
	title: unknown;
	start: Date;
	end: Date;
	resourceIds: (string | number)[];
	extendedProps: Record<string, unknown>;
}): CalendarSelection | null {
	const id = String(event.id);
	if (event.extendedProps.type === 'activity') {
		return {
			kind: 'activity',
			id,
			title: typeof event.title === 'string' ? event.title : '',
			start: event.start,
			end: event.end,
			canBeValidated: event.extendedProps.can_be_validated === true
		};
	}
	if (event.extendedProps.type === 'empty_slot') {
		if (isGeneratedId(id)) {
			return {
				kind: 'new_slot',
				id,
				boothId: String(event.resourceIds[0] ?? ''),
				start: event.start,
				end: event.end
			};
		}
		return { kind: 'empty_slot', id, start: event.start, end: event.end };
	}
	return null;
}

/**
 * Q-26: tooltip of a calendar event (its name is often wider than its box): name, state and
 * period, already translated by the caller.
 */
export function eventTooltip(parts: (string | null | undefined)[]): string {
	return parts.filter((part): part is string => !!part && part.trim() !== '').join('\n');
}

/** Booths of the calendar resources (floor → room → booth), labelled `"<floor> - <room> - <booth>"`. */
export function boothOptions(
	resources: CalendarResource[],
	path: string[] = []
): { value: string; label: string }[] {
	return resources.flatMap((resource) => {
		const labels = [...path, resource.title];
		if (resource.extendedProps.slot_type === 'booth') {
			return [{ value: resource.id, label: labels.join(' - ') }];
		}
		return boothOptions(resource.children ?? [], labels);
	});
}

/**
 * First visible hour of the timeline (Q-30): the earliest time slot hour, one hour earlier for
 * context, else 08:00.
 */
export function scrollTimeOf(hours: readonly string[]): string {
	const first = hours
		.map(Number)
		.filter((hour) => Number.isInteger(hour) && hour >= 0)
		.sort((a, b) => a - b)[0];
	const hour = first === undefined ? 8 : Math.max(0, first - 1);
	return `${String(hour).padStart(2, '0')}:00:00`;
}
