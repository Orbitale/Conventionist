<script lang="ts">
	/**
	 * Éditeur d'un plan (FS PLAN-03 à PLAN-11), en pleine largeur : placement des emplacements,
	 * numéros, renumérotation avec aperçu, publication, réglages (nom, image), export PNG.
	 */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import {
		getMap,
		getMapView,
		listVenueLocations,
		publishMap,
		unpublishMap
	} from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { LocationNodeJsonld, MapForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { notifyMapError } from '#lib/maps/errors.ts';
	import MapEditor from '#lib/maps/MapEditor.svelte';
	import MapExport from '#lib/maps/MapExport.svelte';
	import MapForm from '#lib/maps/MapForm.svelte';
	import RenumberModal from '#lib/maps/RenumberModal.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import BlockedNotice from '#lib/venues/BlockedNotice.svelte';
	import { blockersOf, type Blockers } from '#lib/venues/conflicts.ts';
	import VenuePage from '#lib/venues/VenuePage.svelte';

	const venueId = $derived(page.params.id ?? '');
	const mapId = $derived(page.params.mapId ?? '');
	const map = createQuery(() => api(getMap(mapId)));
	const locations = createQuery(() => api(listVenueLocations(venueId)));
	const locationList = $derived(
		locations.data ? collection<LocationNodeJsonld>(locations.data).member : []
	);

	let renumbering = $state(false);
	let settings = $state(false);
	let busy = $state(false);
	let blocked = $state<Blockers>();
	/** Incrémenté quand les éléments ont changé hors de l'éditeur (renumérotation) : il les relit. */
	let revision = $state(0);

	async function setPublished(current: MapForManagerJsonld, published: boolean) {
		if (busy) return;
		busy = true;
		blocked = undefined;
		try {
			const body = { version: current.version };
			await api(published ? publishMap(current.id, body) : unpublishMap(current.id, body));
			notifySuccess(
				$_(published ? 'maps.editor.publishedDone' : 'maps.editor.unpublishedDone', {
					values: { name: current.name }
				})
			);
		} catch (error) {
			blocked = blockersOf(error);
			if (!blocked) notifyMapError(error);
		} finally {
			await map.reload();
			busy = false;
		}
	}
</script>

{#key `${venueId}/${mapId}`}
	<VenuePage
		{venueId}
		section="maps"
		title={map.data?.name ?? $_('venues.sections.maps')}
		crumbs={[{ label: map.data?.name ?? '…' }]}
		fullWidth
	>
		{#snippet children(venue)}
			<QueryView query={map}>
				{#snippet children(current)}
					<div class="map-actions" data-testid="map-actions">
						<span class="state" data-testid="map-state">
							{current.published ? $_('maps.list.published') : $_('maps.list.draft')}
							· {$_('maps.list.elements', { values: { count: current.elementCount } })}
						</span>
						{#if current.published}
							<ActionButton
								kind="tertiary"
								size="small"
								disabled={busy}
								onclick={() => void setPublished(current, false)}
								testid="map-unpublish"
							>
								{$_('maps.editor.unpublish')}
							</ActionButton>
						{:else}
							<ActionButton
								size="small"
								disabled={busy}
								onclick={() => void setPublished(current, true)}
								testid="map-publish"
							>
								{$_('maps.editor.publish')}
							</ActionButton>
						{/if}
						<ActionButton
							kind="tertiary"
							size="small"
							disabled={current.elementCount === 0}
							onclick={() => (renumbering = true)}
							testid="map-renumber"
						>
							{$_('maps.renumber.button')}
						</ActionButton>
						<ActionButton
							kind="tertiary"
							size="small"
							onclick={() => (settings = true)}
							testid="map-settings"
						>
							{$_('maps.editor.settings')}
						</ActionButton>
						<AppLink
							to={`/manage/venues/${venueId}/maps/${current.id}/preview`}
							class="bx--btn bx--btn--sm bx--btn--tertiary"
							data-testid="map-preview"
						>
							{$_('maps.editor.preview')}
						</AppLink>
						<!-- L'export lit la vue enregistrée du plan : exactement ce que verra le public. -->
						<MapExport map={() => api(getMapView(current.id))} slug={venue.name} />
					</div>

					{#if blocked}
						<BlockedNotice
							title={$_('maps.editor.unpublishBlocked', { values: { name: current.name } })}
							blockers={blocked}
							onclose={() => (blocked = undefined)}
						/>
					{/if}

					{#key `${current.imageId}/${revision}`}
						<MapEditor map={current} locations={locationList} onchange={() => map.reload()} />
					{/key}

					{#if renumbering}
						<RenumberModal
							mapId={current.id}
							version={current.version}
							onclose={() => (renumbering = false)}
							onapplied={async () => {
								await map.reload();
								revision += 1;
							}}
						/>
					{/if}
					{#if settings}
						<MapForm
							{venueId}
							locations={locationList}
							map={current}
							onclose={() => (settings = false)}
							onsaved={() => map.reload()}
						/>
					{/if}
				{/snippet}
			</QueryView>
		{/snippet}
	</VenuePage>
{/key}

<style>
	.map-actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: flex-end;
		margin-bottom: 1rem;
	}
	.state {
		align-self: center;
		margin-right: auto;
		color: var(--cds-text-secondary, #525252);
	}
</style>
