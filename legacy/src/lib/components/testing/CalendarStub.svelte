<script lang="ts">
	import { untrack } from 'svelte';
	import type { CalendarSelection, CalendarViewState } from '#lib/admin/calendar.ts';
	import type { CalendarEntry } from '#lib/types.ts';

	// Test double of EventCalendar.svelte (the real one needs a browser layout engine).
	interface Props {
		entries: CalendarEntry[];
		selectable: boolean;
		onSelect: (selection: CalendarSelection) => void;
		restore?: CalendarViewState | null;
		freeLabel?: string;
	}

	let { entries, selectable, onSelect, restore = null, freeLabel = '' }: Props = $props();

	/** A view that differs per mount: the page must hand it to the next calendar (N-05). */
	const mountedAt = untrack(() => (restore?.scrollLeft ?? 0) + 100);
	export function viewState(): CalendarViewState {
		return { date: '2026-04-11', scrollLeft: mountedAt, scrollTop: 0, pageY: 0 };
	}

	export function removeEvent(id: string): void {
		removed.push(id);
	}

	let removed: string[] = $state([]);
</script>

<ul
	data-testid="calendar"
	data-selectable={selectable}
	data-restored={restore ? `${restore.date}@${restore.scrollLeft}` : ''}
	data-free-label={freeLabel}
>
	{#each entries as entry (entry.id)}
		<li>
			<button
				type="button"
				onclick={() =>
					onSelect(
						entry.extendedProps.type === 'activity'
							? {
									kind: 'activity',
									id: entry.id,
									title: entry.title,
									start: new Date(entry.start),
									end: new Date(entry.end),
									canBeValidated: entry.extendedProps.can_be_validated === true
								}
							: {
									kind: 'empty_slot',
									id: entry.id,
									start: new Date(entry.start),
									end: new Date(entry.end)
								}
					)}
			>
				entry {entry.title || entry.id}
			</button>
		</li>
	{/each}
	<li>
		<button
			type="button"
			onclick={() =>
				onSelect({
					kind: 'new_slot',
					id: '{generated-1}',
					boothId: 'b1',
					start: new Date(2026, 3, 10, 14, 0),
					end: new Date(2026, 3, 10, 15, 30)
				})}
		>
			draw slot
		</button>
	</li>
	<li data-testid="removed">{removed.join(',')}</li>
</ul>
