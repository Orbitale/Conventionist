<script lang="ts">
	/**
	 * Plans affichés d'un évènement (FS PLAN-12) : choisir un plan, puis un emplacement pour voir son
	 * programme. Le plan choisi est dans l'URL (`?map=`), l'emplacement à montrer aussi (`?location=`).
	 * Avant la publication du programme, le plan se lit mais ne mène nulle part (EVT-14).
	 */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { getPublicEventMap } from '#lib/api/generated/endpoints/venue/venue.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { localizePath } from '#lib/i18n/index.ts';
	import MapView from '#lib/maps/MapView.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { loadPublicImage } from './public-file.ts';
	import type { PublicEvent, PublicMap } from './types.ts';

	let {
		event,
		maps,
		path,
		headingLevel = 2
	}: {
		event: PublicEvent;
		maps: readonly Pick<PublicMap, 'id' | 'name'>[];
		/** Page courante, sans langue : le choix d'un plan y reste. */
		path: string;
		/** Niveau du nom du plan ; la légende est un niveau en dessous. */
		headingLevel?: 2 | 3;
	} = $props();

	const selectedId = $derived.by(() => {
		const requested = page.url.searchParams.get('map');
		return (maps.find((map) => map.id === requested) ?? maps[0])?.id;
	});
	const current = createQuery(async () => {
		const id = selectedId;
		return id ? await api(getPublicEventMap(event.slug, id)) : undefined;
	});
</script>

{#if maps.length > 1}
	<nav class="choice" aria-label={$_('site.maps.choose')} data-testid="map-choice">
		<ul>
			{#each maps as map (map.id)}
				<li>
					<AppLink
						to={`${path}?map=${map.id}`}
						current={map.id === selectedId}
						data-sveltekit-reset="false"
					>
						{map.name}
					</AppLink>
				</li>
			{/each}
		</ul>
	</nav>
{/if}
<QueryView query={current}>
	{#snippet children(map)}
		{#if map}
			<svelte:element this={`h${headingLevel}`} class={['name', headingLevel === 3 && 'small']}>
				{map.name}
			</svelte:element>
			{#if map.scheduleLinks}<p class="help">{$_('site.maps.help')}</p>{/if}
			{#key map.id}
				<MapView
					{map}
					exportSlug={event.slug}
					headingLevel={headingLevel === 2 ? 3 : 4}
					loadImage={loadPublicImage}
					exclusivePrint={headingLevel === 2}
					highlight={page.url.searchParams.get('location') ?? undefined}
					hrefFor={map.scheduleLinks
						? (element) =>
								localizePath($locale ?? 'fr', `/e/${event.slug}/locations/${element.locationId}`)
						: undefined}
				/>
			{/key}
		{/if}
	{/snippet}
</QueryView>

<style>
	.name {
		margin: 0 0 0.25rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.name.small {
		font-size: 1.125rem;
	}
	.help {
		margin-bottom: 1rem;
	}
	.choice ul {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-bottom: 1.25rem;
	}
	.choice :global(a) {
		display: flex;
		align-items: center;
		min-height: 2.75rem;
		padding: 0 1rem;
		border: 1px solid var(--cds-border-strong, #8d8d8d);
		color: var(--cds-text-primary, #161616);
		text-decoration: none;
	}
	.choice :global(a[aria-current='page']) {
		background: var(--cds-text-primary, #161616);
		color: var(--cds-background, #ffffff);
		font-weight: 600;
	}
</style>
