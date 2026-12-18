<script lang="ts">
	/**
	 * Aperçu d'un plan (FS PLAN-12) : la vue enregistrée, rendue par le composant de lecture
	 * `MapView` — celui du site public et de « Mon espace ». Chaque élément mène à l'agencement.
	 */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { getMapView } from '#lib/api/generated/endpoints/venue/venue.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { localizePath } from '#lib/i18n/index.ts';
	import MapView from '#lib/maps/MapView.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import VenuePage from '#lib/venues/VenuePage.svelte';

	const venueId = $derived(page.params.id ?? '');
	const mapId = $derived(page.params.mapId ?? '');
	const view = createQuery(() => api(getMapView(mapId)));
	const layoutPath = $derived(
		localizePath(page.params.locale ?? 'fr', `/manage/venues/${venueId}/locations`)
	);
</script>

{#key `${venueId}/${mapId}`}
	<VenuePage
		{venueId}
		section="maps"
		title={$_('maps.preview.title', { values: { name: view.data?.name ?? '…' } })}
		crumbs={[
			{ label: view.data?.name ?? '…', to: `/manage/venues/${venueId}/maps/${mapId}` },
			{ label: $_('maps.editor.preview') }
		]}
		fullWidth
	>
		{#snippet children(venue)}
			<p class="intro">
				{$_('maps.preview.intro')}
				<AppLink to={`/manage/venues/${venueId}/maps/${mapId}`} class="bx--link">
					{$_('maps.preview.back')}
				</AppLink>
			</p>
			<QueryView query={view}>
				{#snippet children(data)}
					<MapView map={data} hrefFor={() => layoutPath} exportSlug={venue.name} />
				{/snippet}
			</QueryView>
		{/snippet}
	</VenuePage>
{/key}

<style>
	.intro {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
</style>
