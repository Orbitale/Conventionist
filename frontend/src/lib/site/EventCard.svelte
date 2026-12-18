<script lang="ts">
	/** Un évènement dans la liste de l'accueil. */
	import { _, locale } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { eventDates } from './format.ts';
	import PublicImage from './PublicImage.svelte';
	import type { PublicEventSummary } from './types.ts';

	let { event }: { event: PublicEventSummary } = $props();
</script>

<li class="card" data-testid="event-card">
	{#if event.coverId}<div class="cover"><PublicImage imageId={event.coverId} /></div>{/if}
	<div class="body">
		<h3><AppLink to={`/e/${event.slug}`} class="name">{event.name}</AppLink></h3>
		<p class="dates">{eventDates(event, event.timezone, $locale ?? 'fr')}</p>
		<p>{[event.venueName, event.venueCity].filter(Boolean).join(', ')}</p>
		{#if event.summary}<p class="summary">{event.summary}</p>{/if}
		{#if event.finished}<p class="summary">{$_('site.home.finished')}</p>{/if}
	</div>
</li>

<style>
	.card {
		position: relative;
		display: flex;
		flex-direction: column;
		border: 1px solid var(--cds-border-subtle, #e0e0e0);
		background: var(--cds-layer, #f4f4f4);
	}
	.card:hover {
		background: var(--cds-layer-hover, #e5e5e5);
	}
	.cover {
		aspect-ratio: 16 / 7;
		overflow: hidden;
		background: var(--cds-border-subtle, #e0e0e0);
	}
	.body {
		padding: 1rem;
	}
	h3 {
		margin: 0 0 0.25rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	p {
		margin: 0;
	}
	.dates {
		font-weight: 600;
	}
	.summary {
		margin-top: 0.5rem;
		color: var(--cds-text-secondary, #525252);
	}
	.card :global(.name) {
		color: var(--cds-link-primary, #0f62fe);
		overflow-wrap: anywhere;
		text-decoration: none;
	}
	.card:hover :global(.name) {
		text-decoration: underline;
	}
	.card :global(.name)::after {
		position: absolute;
		inset: 0;
		content: '';
	}
	.card :global(.name:focus) {
		outline: none;
	}
	.card :global(.name:focus-visible)::after {
		outline: 2px solid var(--cds-focus, #0f62fe);
	}
</style>
