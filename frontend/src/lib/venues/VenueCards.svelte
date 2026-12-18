<script lang="ts">
	/** Cartes de lieux : nom, ville, nombre d'emplacements et d'évènements (FS LIEU-01). */
	import { _ } from 'svelte-i18n';
	import type { VenueForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import AppLink from '#lib/ui/AppLink.svelte';

	let { venues }: { venues: readonly VenueForManagerJsonld[] } = $props();
</script>

<ul class="cards" data-testid="venue-cards">
	{#each venues as venue (venue.id)}
		<li>
			<AppLink to={`/manage/venues/${venue.id}`} class="card" data-testid="venue-card">
				<span class="name">{venue.name}</span>
				<span class="city">{venue.city ?? venue.address}</span>
				<span class="counts">
					{$_('venues.list.locations', { values: { count: venue.locationCount } })}
					·
					{$_('venues.list.events', { values: { count: venue.eventCount } })}
				</span>
			</AppLink>
		</li>
	{/each}
</ul>

<style>
	.cards {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(min(100%, 18rem), 1fr));
		gap: 1rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.cards :global(a.card) {
		display: flex;
		flex-direction: column;
		gap: 0.25rem;
		min-height: 8rem;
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
	.city,
	.counts {
		color: var(--cds-text-secondary, #525252);
	}
	.counts {
		margin-top: auto;
		font-size: 0.875rem;
	}
</style>
