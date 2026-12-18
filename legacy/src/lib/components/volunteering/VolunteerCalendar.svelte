<script lang="ts">
	import '@event-calendar/core/index.css';
	import { Calendar, Interaction, ResourceTimeline } from '@event-calendar/core';
	import { untrack } from 'svelte';
	import type { VolunteeringOverview } from '#lib/types.ts';
	import { planningEvents, planningRange, planningResources } from '#lib/volunteering/planning.ts';

	interface Props {
		overview: VolunteeringOverview;
		locale: string;
		/** Tooltip of a shift box (names are often wider than their box, Q-26). */
		describe?: (shiftId: string) => string;
		onSelect: (shiftId: string) => void;
	}

	let { overview, locale, describe, onSelect }: Props = $props();

	// V-14 (docs/VOLUNTEERS.md C.4): the chronological planning, same @event-calendar setup as the
	// activity calendar (`EventCalendar.svelte`: `resourceTimelineDay`, Bootstrap theme), one row per
	// post grouped by team, one box per shift coloured by fill status. Read-only: a click opens the
	// assignment dialog of the shift. Built once per mount: the page re-creates it after a change.
	const plugins = [ResourceTimeline, Interaction];

	const narrow =
		typeof window !== 'undefined' && window.matchMedia?.('(max-width: 575.98px)').matches;

	function nextDay(value: string): string {
		const date = new Date(`${value}T00:00:00`);
		date.setDate(date.getDate() + 1);
		const pad = (n: number) => String(n).padStart(2, '0');
		return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
	}

	function eventContent(info: { event: Calendar.Event }) {
		const title = document.createElement('span');
		title.className = 'ec-event-title conventionist-event-title';
		title.textContent = typeof info.event.title === 'string' ? info.event.title : '';
		return { domNodes: [title] };
	}

	const options: Calendar.Options = untrack(() => {
		const range = planningRange(overview);
		const firstHour = Math.max(
			0,
			Math.min(8, ...overview.shifts.map((shift) => Number(shift.starts_at.slice(11, 13)))) - 1
		);
		return {
			view: 'resourceTimelineDay',
			height: 'auto',
			locale,
			eventTimeFormat: { timeStyle: 'short' },
			slotLabelFormat: { timeStyle: 'short' },
			slotWidth: narrow ? 36 : 64,
			scrollTime: `${String(firstHour).padStart(2, '0')}:00:00`,
			nowIndicator: false,
			selectable: false,
			editable: false,
			eventStartEditable: false,
			eventDurationEditable: false,
			pointer: false,
			resources: planningResources(overview) as unknown as Calendar.ResourceInput[],
			events: planningEvents(overview),
			// The first event day (set-up shifts the day before are one click away).
			date: overview.event.starts_at.slice(0, 10),
			highlightedDates: [
				overview.event.starts_at.slice(0, 10),
				overview.event.ends_at.slice(0, 10)
			],
			validRange: { start: range.first, end: nextDay(range.last) },
			headerToolbar: { start: 'title', center: '', end: 'prev,next' },
			eventContent,
			eventDidMount: (info) => {
				const text = describe?.(String(info.event.id));
				if (text) {
					info.el.title = text;
				}
			},
			resourceLabelDidMount: (info) => {
				if (typeof info.resource.title === 'string') {
					info.el.title = info.resource.title;
				}
			},
			eventClick: (info) => onSelect(String(info.event.id))
		};
	});
</script>

<div class="volunteer-calendar-wrapper overflow-auto" style="min-height: 300px">
	<Calendar {plugins} {options} />
</div>

<style>
	/* Same theme as the activity calendar (Q-25: Bootstrap light and dark). */
	.volunteer-calendar-wrapper :global(.ec) {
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
		--ec-highlight-color: color-mix(in srgb, var(--bs-primary) 6%, var(--bs-body-bg));
		--ec-popup-bg-color: var(--bs-body-bg);
	}
	:global([data-bs-theme='dark']) .volunteer-calendar-wrapper :global(.ec) {
		color-scheme: dark;
		--ec-highlight-color: var(--bs-primary-bg-subtle);
	}
	.volunteer-calendar-wrapper :global(.ec-event) {
		cursor: pointer;
	}
	.volunteer-calendar-wrapper :global(.conventionist-event-title) {
		display: block;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		font-size: 0.8125rem;
	}
	@media (max-width: 575.98px) {
		.volunteer-calendar-wrapper :global(.ec-row-head) {
			max-inline-size: 8rem;
			padding-inline: 0.375rem;
			font-size: 0.8125rem;
		}
	}
</style>
