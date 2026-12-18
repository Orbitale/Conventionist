<script lang="ts">
	/**
	 * Plans d'un lieu (FS PLAN-01, PLAN-02) : une carte par variante — vignette, nom, nombre
	 * d'éléments, publié ou non ; créer, dupliquer, réordonner, supprimer. Le nom, l'image et la
	 * publication se règlent dans l'éditeur du plan.
	 */
	import { Modal, Tag, TextInput } from 'carbon-components-svelte';
	import Add from 'carbon-icons-svelte/lib/Add.svelte';
	import { _ } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import ApiImage from '#lib/api/ApiImage.svelte';
	import { api, ValidationError } from '#lib/api/errors.ts';
	import {
		deleteMap,
		duplicateMap,
		listVenueLocations,
		listVenueMaps,
		moveMap
	} from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { LocationNodeJsonld, MapForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { localizePath } from '#lib/i18n/index.ts';
	import { mapErrorText, notifyMapError } from '#lib/maps/errors.ts';
	import MapForm from '#lib/maps/MapForm.svelte';
	import { mapImagePath } from '#lib/maps/types.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { violationMessage } from '#lib/ui/form/form.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import BlockedNotice from '#lib/venues/BlockedNotice.svelte';
	import { blockersOf, type Blockers } from '#lib/venues/conflicts.ts';
	import VenuePage from '#lib/venues/VenuePage.svelte';

	const venueId = $derived(page.params.id ?? '');
	const maps = createQuery(() => api(listVenueMaps(venueId, { itemsPerPage: 100 })));
	const locations = createQuery(() => api(listVenueLocations(venueId)));
	const locationList = $derived(
		locations.data ? collection<LocationNodeJsonld>(locations.data).member : []
	);

	let creating = $state(false);
	let blocked = $state<{ title: string; blockers: Blockers }>();
	let copying = $state<MapForManagerJsonld>();
	let copyName = $state('');
	let copyError = $state<string>();
	let busy = $state(false);

	const editorPath = (map: MapForManagerJsonld) => `/manage/venues/${venueId}/maps/${map.id}`;

	async function opened(map: MapForManagerJsonld) {
		// eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin préfixé par la langue
		await goto(localizePath(page.params.locale ?? 'fr', editorPath(map)));
	}

	async function move(map: MapForManagerJsonld, position: number) {
		if (busy) return;
		busy = true;
		try {
			await api(moveMap(map.id, { position, version: map.version }));
			await maps.reload();
			notifySuccess($_('maps.list.moved', { values: { name: map.name, position: position + 1 } }));
		} catch (error) {
			notifyMapError(error);
			await maps.reload();
		} finally {
			busy = false;
		}
	}

	async function remove(map: MapForManagerJsonld) {
		blocked = undefined;
		if (!(await confirmDeletion(map.name))) return;
		try {
			await api(deleteMap(map.id));
			notifySuccess($_('maps.list.deleted', { values: { name: map.name } }));
			await maps.reload();
		} catch (error) {
			const blockers = blockersOf(error);
			if (blockers) {
				blocked = {
					title: $_('maps.list.deleteBlocked', { values: { name: map.name } }),
					blockers
				};
			} else notifyMapError(error);
		}
	}

	function openCopy(map: MapForManagerJsonld) {
		copying = map;
		copyName = $_('maps.list.copyName', { values: { name: map.name } }).slice(0, 120);
		copyError = undefined;
	}

	async function duplicate() {
		if (!copying || busy) return;
		if (copyName.trim() === '') {
			copyError = $_('maps.form.nameRequired');
			return;
		}
		busy = true;
		try {
			const copy = await api(duplicateMap(copying.id, { name: copyName.trim() }));
			copying = undefined;
			notifySuccess($_('maps.list.duplicated', { values: { name: copy.name } }));
			await maps.reload();
		} catch (error) {
			const violation = error instanceof ValidationError ? error.violations[0] : undefined;
			copyError = violation ? violationMessage(violation) : mapErrorText(error);
		} finally {
			busy = false;
		}
	}
</script>

{#key venueId}
	<VenuePage {venueId} section="maps">
		{#snippet actions()}
			<ActionButton icon={Add} onclick={() => (creating = true)} testid="map-create">
				{$_('maps.list.create')}
			</ActionButton>
		{/snippet}
		{#if blocked}
			<BlockedNotice
				title={blocked.title}
				blockers={blocked.blockers}
				onclose={() => (blocked = undefined)}
			/>
		{/if}
		<QueryView
			query={maps}
			isEmpty={(data) => collection(data).member.length === 0}
			emptyTitle={$_('maps.list.emptyTitle')}
			emptyText={$_('maps.list.emptyText')}
		>
			{#snippet children(data)}
				{const list = $derived(collection<MapForManagerJsonld>(data).member)}
				<ul class="cards" data-testid="map-cards">
					{#each list as map, index (map.id)}
						<li data-testid="map-card" data-name={map.name}>
							<div class="thumb">
								<ApiImage src={mapImagePath(map.imageId)} alt="" />
							</div>
							<div class="body">
								<h2>
									<AppLink to={editorPath(map)} class="bx--link" data-testid="map-open">
										{map.name}
									</AppLink>
								</h2>
								<p class="meta">
									<Tag size="sm" type={map.published ? 'green' : 'gray'}>
										{map.published ? $_('maps.list.published') : $_('maps.list.draft')}
									</Tag>
									{$_('maps.list.elements', { values: { count: map.elementCount } })}
								</p>
								<div class="row">
									<ActionButton
										kind="ghost"
										size="small"
										disabled={busy || index === 0}
										onclick={() => void move(map, index - 1)}
										testid="map-up"
									>
										{$_('maps.list.up')}<span class="bx--visually-hidden">&nbsp;{map.name}</span>
									</ActionButton>
									<ActionButton
										kind="ghost"
										size="small"
										disabled={busy || index === list.length - 1}
										onclick={() => void move(map, index + 1)}
										testid="map-down"
									>
										{$_('maps.list.down')}<span class="bx--visually-hidden">
											&nbsp;{map.name}
										</span>
									</ActionButton>
									<ActionButton
										kind="ghost"
										size="small"
										onclick={() => openCopy(map)}
										testid="map-duplicate"
									>
										{$_('maps.list.duplicate')}<span class="bx--visually-hidden">
											&nbsp;{map.name}
										</span>
									</ActionButton>
									<ActionButton
										kind="danger-tertiary"
										size="small"
										onclick={() => void remove(map)}
										testid="map-delete"
									>
										{$_('ui.confirm.delete')}<span class="bx--visually-hidden">
											&nbsp;{map.name}
										</span>
									</ActionButton>
								</div>
							</div>
						</li>
					{/each}
				</ul>
			{/snippet}
		</QueryView>
	</VenuePage>
{/key}

{#if creating}
	<MapForm {venueId} locations={locationList} onclose={() => (creating = false)} onsaved={opened} />
{/if}

{#if copying}
	<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
	<Modal
		open
		hasForm
		size="sm"
		modalHeading={$_('maps.list.duplicateTitle', { values: { name: copying.name } })}
		primaryButtonText={$_('maps.list.duplicate')}
		primaryButtonDisabled={busy}
		secondaryButtonText={$_('ui.confirm.cancel')}
		iconDescription={$_('ui.close')}
		selectorPrimaryFocus="#map-copy-name"
		data-testid="map-duplicate-modal"
		on:click:button--secondary={() => (copying = undefined)}
		on:close={() => (copying = undefined)}
		on:submit={() => void duplicate()}
	>
		<TextInput
			id="map-copy-name"
			labelText={$_('maps.form.name')}
			helperText={$_('maps.list.duplicateHelp')}
			maxlength={LIMITS.name}
			required
			invalid={Boolean(copyError)}
			invalidText={copyError ?? ''}
			aria-describedby={copyError ? 'error-map-copy-name' : undefined}
			bind:value={copyName}
		/>
	</Modal>
{/if}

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
		flex-direction: column;
		background: var(--cds-layer-01, #f4f4f4);
	}
	.thumb {
		display: flex;
		align-items: center;
		justify-content: center;
		height: 10rem;
		overflow: hidden;
		background: var(--cds-layer-02, #ffffff);
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.thumb :global(img) {
		width: 100%;
		height: 100%;
		object-fit: contain;
	}
	.body {
		padding: 1rem;
	}
	h2 {
		margin: 0 0 0.5rem;
		font-size: 1.125rem;
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	.meta {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: center;
		margin: 0 0 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.row {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
	}
</style>
