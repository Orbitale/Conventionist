<script lang="ts">
	import '@event-calendar/core/index.css';
	// The `svelte` export condition of @event-calendar/core 5 (used by Vite) exposes the
	// `Calendar` component and the plugins, not `createCalendar()`.
	import { Calendar, Interaction, ResourceTimeline } from '@event-calendar/core';
	import { onMount, tick, untrack } from 'svelte';
	import {
		generatedId,
		restoredDate,
		scrollTimeOf,
		selectionOf,
		toCalendarEvents,
		type CalendarSelection,
		type CalendarViewState
	} from '#lib/admin/calendar.ts';
	import type { CalendarEntry, CalendarResource } from '#lib/types.ts';

	interface Props {
		resources: CalendarResource[];
		entries: CalendarEntry[];
		locale: string;
		/** Event dates (wall clock): initial date, valid range, highlighted dates. */
		startsAt: string;
		endsAt: string;
		/** Start hours of the time slots (`HH`): the timeline opens at the first one (Q-30). */
		hours?: string[];
		/** ADM-017: create time slots by selecting a range on a booth row. */
		selectable: boolean;
		/** Title of the temporary slots ("⚠ Time slot is not yet saved!"). */
		unsavedTitle: string;
		/** Label of the free time slots ("Free slot", N-06). */
		freeLabel?: string;
		/** View of the previous calendar, restored after a re-creation (N-05). */
		restore?: CalendarViewState | null;
		/** Tooltip of an event (Q-26: names are often wider than their box). */
		describe?: (event: Calendar.Event, timeText: string) => string;
		onSelect: (selection: CalendarSelection) => void;
	}

	let {
		resources,
		entries,
		locale,
		startsAt,
		endsAt,
		hours = [],
		selectable,
		unsavedTitle,
		freeLabel = '',
		restore = null,
		describe,
		onSelect
	}: Props = $props();

	// Wrapper of @event-calendar (port of assets/admin/displayCalendar.js), view
	// `resourceTimelineDay` (OQ-029).
	// The component's typings do not declare its exported methods (`addEvent`, `unselect`...):
	// the instance is the `Calendar` API object at runtime.
	let instance: unknown = $state();
	const calendar = $derived(instance as Calendar | undefined);
	const plugins = [ResourceTimeline, Interaction];

	let wrapper: HTMLDivElement | undefined = $state();

	function mainElement(): HTMLElement | null {
		return wrapper?.querySelector<HTMLElement>('.ec-main') ?? null;
	}

	/** Day and scroll positions shown, to restore them in the next calendar (N-05). */
	export function viewState(): CalendarViewState | null {
		const main = mainElement();
		const view = calendar?.getView();
		if (!main || !view) {
			return null;
		}
		const day = view.currentStart;
		const pad = (n: number) => String(n).padStart(2, '0');
		return {
			date: `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())}`,
			scrollLeft: main.scrollLeft,
			scrollTop: main.scrollTop,
			pageY: window.scrollY
		};
	}

	// QUIRKS-2 N-05: after a save/accept/reject the calendar is re-created (Q-27); it reopens where
	// the user was, after the library's own initial scroll (`scrollTime`, applied after a tick).
	onMount(() => {
		const previous = untrack(() => restore);
		if (!previous) {
			return;
		}
		let frame = 0;
		void tick().then(() => {
			frame = requestAnimationFrame(() => {
				const main = mainElement();
				if (main) {
					main.scrollLeft = previous.scrollLeft;
					main.scrollTop = previous.scrollTop;
				}
				window.scrollTo({ top: previous.pageY, behavior: 'instant' });
			});
		});
		return () => cancelAnimationFrame(frame);
	});

	/** Removes a temporary slot (the "Remove" button of the modal). */
	export function removeEvent(id: string): void {
		calendar?.removeEventById(id);
	}

	function dateOnly(value: string): string {
		return value.slice(0, 10);
	}

	function nextDay(value: string): string {
		const date = new Date(`${dateOnly(value)}T00:00:00`);
		date.setDate(date.getDate() + 1);
		const pad = (n: number) => String(n).padStart(2, '0');
		return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
	}

	/** Q-30: phones get narrower hour columns, so that a few hours fit on screen. */
	const narrow =
		typeof window !== 'undefined' && window.matchMedia?.('(max-width: 575.98px)').matches;

	/** Q-26: the event box only shows the name (its position already gives the time). */
	function eventContent(info: { event: Calendar.Event }) {
		const title = document.createElement('span');
		title.className = 'ec-event-title conventionist-event-title';
		title.textContent = typeof info.event.title === 'string' ? info.event.title : '';
		if (info.event.extendedProps?.type === 'empty_slot') {
			// N-06: the label of a free slot is in its title ("Free slot").
			title.classList.add('fst-italic');
		}
		return { domNodes: [title] };
	}

	// The options are built once per mount: the page re-creates this component when its data
	// changes (`{#key}`), so that no temporary event survives a reload (Q-27).
	const calendarOptions: Calendar.Options = untrack(() => ({
		view: 'resourceTimelineDay',
		height: 'auto',
		locale,
		eventTimeFormat: { timeStyle: 'short' },
		slotLabelFormat: { timeStyle: 'short' },
		slotWidth: narrow ? 36 : 64,
		scrollTime: scrollTimeOf(hours),
		nowIndicator: false,
		selectable,
		editable: false,
		eventStartEditable: false,
		eventDurationEditable: false,
		pointer: true,
		resources: resources as Calendar.ResourceInput[],
		events: toCalendarEvents(entries, freeLabel),
		date: restoredDate(restore, startsAt, endsAt),
		highlightedDates: [dateOnly(startsAt), dateOnly(endsAt)],
		validRange: { start: dateOnly(startsAt), end: nextDay(endsAt) },
		headerToolbar: { start: 'title', center: '', end: 'prev,next' },
		eventContent,
		eventDidMount: (info) => {
			const text = describe?.(info.event, info.timeText);
			if (text) {
				info.el.title = text;
			}
		},
		resourceLabelDidMount: (info) => {
			if (typeof info.resource.title === 'string') {
				info.el.title = info.resource.title;
			}
		},
		select: (info) => {
			if (info.allDay || info.resource?.extendedProps?.slot_type !== 'booth') {
				calendar?.unselect();
				return;
			}
			calendar?.addEvent({
				id: generatedId(),
				start: info.start,
				end: info.end,
				resourceIds: [info.resource.id],
				title: `⚠ ${unsavedTitle}`,
				extendedProps: { type: 'empty_slot' }
			});
			calendar?.unselect();
		},
		eventClick: (info) => {
			const selection = selectionOf(info.event);
			if (selection) {
				onSelect(selection);
			}
		}
	}));
</script>

<div class="event-calendar-wrapper overflow-auto" style="min-height: 500px" bind:this={wrapper}>
	<Calendar bind:this={instance} {plugins} options={calendarOptions} />
</div>

<style>
	/* Q-25: the calendar follows the Bootstrap theme (light and dark). */
	.event-calendar-wrapper :global(.ec) {
		--ec-bg-color: var(--bs-body-bg);
		--ec-text-color: var(--bs-body-color);
		--ec-border-color: var(--bs-border-color);
		--ec-color-400: var(--bs-secondary-color);
		--ec-color-300: var(--bs-border-color);
		--ec-color-200: var(--bs-secondary-bg);
		--ec-color-100: var(--bs-tertiary-bg);
		--ec-color-50: var(--bs-body-bg);
		--ec-button-bg-color: var(--bs-body-bg);
		--ec-button-text-color: var(--bs-body-color);
		--ec-button-active-bg-color: var(--bs-secondary-bg);
		--ec-today-bg-color: var(--bs-tertiary-bg);
		/* N-07: a light tint, so that the hour lines stay visible on the event days. */
		--ec-highlight-color: color-mix(in srgb, var(--bs-primary) 6%, var(--bs-body-bg));
		--ec-popup-bg-color: var(--bs-body-bg);
	}
	:global([data-bs-theme='dark']) .event-calendar-wrapper :global(.ec) {
		color-scheme: dark;
		--ec-highlight-color: var(--bs-primary-bg-subtle);
	}
	/* N-06: free time slots are outlined boxes labelled "Free slot", readable in both themes. */
	.event-calendar-wrapper :global(.ec-event.conventionist-free-slot) {
		background-color: var(--bs-body-bg);
		color: var(--bs-body-color);
		border: 1px dashed var(--bs-secondary-color);
	}
	/* Q-26: the name uses the whole box, ellipsis when it does not fit (full name in the tooltip). */
	.event-calendar-wrapper :global(.conventionist-event-title) {
		display: block;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		font-size: 0.8125rem;
	}
	/* Q-30: on phones the booth column stays narrow, so that the time grid gets the room. */
	@media (max-width: 575.98px) {
		.event-calendar-wrapper :global(.ec-row-head) {
			max-inline-size: 8rem;
			padding-inline: 0.375rem;
			font-size: 0.8125rem;
		}
		/* QUIRKS-2 Q-30: booth names often share their start ("Hall jeux 01", "Hall jeux 02"):
			they wrap on up to three lines instead of being cut at the same place. */
		.event-calendar-wrapper :global(.ec-row-head > span:last-child) {
			display: -webkit-box;
			-webkit-box-orient: vertical;
			-webkit-line-clamp: 3;
			line-clamp: 3;
			overflow: hidden;
			white-space: normal;
			overflow-wrap: anywhere;
			line-height: 1.15;
		}
	}
</style>
