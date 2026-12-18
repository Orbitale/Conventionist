<script lang="ts">
	/**
	 * Aperçu, impression et export d'un plan publié du lieu (FS PLAN-10), pour un gestionnaire
	 * d'évènement qui ne gère pas le lieu, y compris avant la publication de l'évènement.
	 */
	import { Select, SelectItem } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { getMapView } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { PublishedMapSummaryJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import MapView from '#lib/maps/MapView.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { setParams } from './navigate.ts';

	let { maps, slug }: { maps: readonly PublishedMapSummaryJsonld[]; slug: string } = $props();

	const uid = $props.id();
	const selectedId = $derived.by(() => {
		const asked = page.url.searchParams.get('map');
		return (maps.find(({ id }) => id === asked) ?? maps[0])?.id;
	});
	const view = createQuery(async () => {
		const id = selectedId;
		return id ? await api(getMapView(id)) : undefined;
	});
</script>

<section aria-labelledby="{uid}-title" data-testid="maps-preview">
	<h2 id="{uid}-title">{$_('events.maps.preview')}</h2>
	<p class="hint">{$_('events.maps.previewHelp')}</p>
	{#if maps.length > 1}
		<div class="choice">
			<Select
				id="{uid}-map"
				labelText={$_('events.maps.previewChoice')}
				bind:selected={() => selectedId ?? '', (id) => void setParams({ map: String(id) })}
			>
				{#each maps as map (map.id)}<SelectItem value={map.id} text={map.name} />{/each}
			</Select>
		</div>
	{/if}
	<QueryView query={view}>
		{#snippet children(map)}
			{#if map}
				{#key map.id}<MapView {map} exportSlug={slug} headingLevel={3} />{/key}
			{/if}
		{/snippet}
	</QueryView>
</section>

<style>
	section {
		margin-top: 3rem;
	}
	h2 {
		margin-bottom: 0.25rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.hint {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
	.choice {
		max-width: 24rem;
		margin-bottom: 1rem;
	}
</style>
