<script lang="ts">
	/** Une section de « Mes évènements » : des cartes, avec ce qui attend une action (EVT-01). */
	import { _, locale } from 'svelte-i18n';
	import type { EventSummaryForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import EventTags from './EventTags.svelte';

	let { events }: { events: EventSummaryForManagerJsonld[] } = $props();

	const PENDING = [
		'pendingProposals',
		'openRequests',
		'pendingVolunteers',
		'understaffedShifts'
	] as const;
	const pendingOf = (event: EventSummaryForManagerJsonld) =>
		PENDING.filter((key) => event[key] > 0);

	const date = (value: string, timeZone: string) =>
		formatDate(value, $locale ?? DEFAULT_LOCALE, timeZone);
	function dates(event: EventSummaryForManagerJsonld) {
		const start = date(event.startsAt, event.timezone);
		const end = date(event.endsAt, event.timezone);
		return start === end ? start : $_('events.dates', { values: { start, end } });
	}
</script>

<ul class="cards" data-testid="event-cards">
	{#each events as event (event.id)}
		<li>
			<AppLink to={`/manage/events/${event.id}`} class="card" data-testid="event-card">
				<span class="name">{event.name}</span>
				<span class="meta">{dates(event)}</span>
				<span class="meta">{event.venueName}</span>
				<EventTags {event} />
				{#if pendingOf(event).length > 0}
					<span class="pending">
						{#each pendingOf(event) as key (key)}
							<span>{$_(`events.pending.${key}`, { values: { count: event[key] } })}</span>
						{/each}
					</span>
				{/if}
			</AppLink>
		</li>
	{/each}
</ul>

<style>
	.cards {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(min(100%, 20rem), 1fr));
		gap: 1rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.cards li {
		display: flex;
	}
	.cards :global(a.card) {
		display: flex;
		flex: 1;
		flex-direction: column;
		gap: 0.25rem;
		min-width: 0;
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
		color: var(--cds-text-primary, #161616);
		text-decoration: none;
		overflow-wrap: anywhere;
	}
	.cards :global(a.card:hover) {
		background: var(--cds-layer-hover-01, #e8e8e8);
	}
	.cards :global(a.card:focus-visible) {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.name {
		font-size: 1.25rem;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
	}
	.pending {
		display: flex;
		flex-direction: column;
		margin-top: auto;
		padding-top: 0.5rem;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
		font-size: 0.875rem;
		font-weight: 600;
	}
</style>
