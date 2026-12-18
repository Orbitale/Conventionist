<script lang="ts">
	/**
	 * Plans affichés au public et leur ordre (FS EVT-07) : choix parmi les plans PUBLIÉS du lieu.
	 * L'ordre se règle par boutons, utilisables au clavier et au doigt.
	 */
	import { Checkbox } from 'carbon-components-svelte';
	import { tick } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { api, StaleObjectError } from '#lib/api/errors.ts';
	import {
		getEventDisplayedMaps,
		setEventDisplayedMaps
	} from '#lib/api/generated/endpoints/event/event.ts';
	import { listVenuePublishedMaps } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { PublishedMapSummaryJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { notifyEventError } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import MapsPreview from '#lib/events/MapsPreview.svelte';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import UnsavedGuard from '#lib/ui/form/UnsavedGuard.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	let selected = $state<string[]>([]);
	let saved = $state.raw<string[]>([]);
	let version = $state(0);
	let busy = $state(false);
	let announcement = $state('');

	const maps = createQuery(async () => {
		const { id, event } = workspace;
		const [displayed, published] = await Promise.all([
			api(getEventDisplayedMaps(id)),
			api(listVenuePublishedMaps(event.venueId))
		]);
		const list = collection<PublishedMapSummaryJsonld>(published).member;
		// Un plan dépublié depuis n'est plus proposable : il sort de la sélection.
		saved = displayed.mapIds;
		selected = displayed.mapIds.filter((mapId) => list.some((map) => map.id === mapId));
		version = displayed.version;
		return list;
	});

	const dirty = $derived(JSON.stringify(selected) !== JSON.stringify(saved));
	const ordered = (list: PublishedMapSummaryJsonld[]) => [
		...selected.flatMap((id) => list.find((map) => map.id === id) ?? []),
		...list.filter((map) => !selected.includes(map.id))
	];

	function toggle(id: string, checked: boolean) {
		if (checked === selected.includes(id)) return;
		selected = checked ? [...selected, id] : selected.filter((other) => other !== id);
	}

	async function move(map: PublishedMapSummaryJsonld, step: -1 | 1) {
		const from = selected.indexOf(map.id);
		const to = from + step;
		if (from < 0 || to < 0 || to >= selected.length) return;
		const next = [...selected];
		next.splice(from, 1);
		next.splice(to, 0, map.id);
		selected = next;
		announcement = $_('events.maps.moved', { values: { name: map.name, position: to + 1 } });
		await tick();
		const side = to === 0 ? 'down' : to === next.length - 1 ? 'up' : step < 0 ? 'up' : 'down';
		document.getElementById(`map-${side}-${map.id}`)?.focus();
	}

	async function save() {
		busy = true;
		try {
			const result = await api(
				setEventDisplayedMaps(workspace.id, { mapIds: $state.snapshot(selected), version })
			);
			saved = result.mapIds;
			selected = [...result.mapIds];
			version = result.version;
			notifySuccess($_('events.maps.saved'));
			await workspace.reload();
		} catch (error) {
			notifyEventError(error);
			if (error instanceof StaleObjectError) await maps.reload();
		} finally {
			busy = false;
		}
	}
</script>

<UnsavedGuard {dirty} />
<EventPage title={$_('events.maps.title')} section="settings">
	<p class="hint">{$_('events.maps.help')}</p>
	<QueryView
		query={maps}
		isEmpty={(list) => list.length === 0}
		emptyTitle={$_('events.maps.empty')}
		emptyText={$_('events.maps.emptyText')}
	>
		{#snippet children(list)}
			<ReadOnly>
				<ul data-testid="displayed-maps">
					{#each ordered(list) as map (map.id)}
						{const rank = $derived(selected.indexOf(map.id))}
						<li>
							<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
							<Checkbox
								labelText={map.name}
								checked={rank >= 0}
								on:check={({ detail }) => toggle(map.id, detail)}
							/>
							{#if rank >= 0}
								<span class="order">
									<span class="rank">
										{$_('events.maps.rank', { values: { position: rank + 1 } })}
									</span>
									<button
										type="button"
										id="map-up-{map.id}"
										class="bx--btn bx--btn--ghost bx--btn--sm"
										disabled={rank === 0}
										onclick={() => void move(map, -1)}
									>
										{$_('events.maps.up')}<span class="bx--visually-hidden">&nbsp;{map.name}</span>
									</button>
									<button
										type="button"
										id="map-down-{map.id}"
										class="bx--btn bx--btn--ghost bx--btn--sm"
										disabled={rank === selected.length - 1}
										onclick={() => void move(map, 1)}
									>
										{$_('events.maps.down')}<span class="bx--visually-hidden">
											&nbsp;{map.name}
										</span>
									</button>
								</span>
							{/if}
						</li>
					{/each}
				</ul>
				<ActionButton
					onclick={() => void save()}
					loading={busy}
					disabled={!dirty}
					testid="maps-save"
				>
					{$_('ui.form.save')}
				</ActionButton>
			</ReadOnly>
			<MapsPreview maps={list} slug={workspace.event.slug} />
		{/snippet}
	</QueryView>
	<p class="bx--visually-hidden" role="status">{announcement}</p>
</EventPage>

<style>
	.hint {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
	ul {
		max-width: 44rem;
		margin: 0 0 1.5rem;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0 1rem;
		align-items: center;
		justify-content: space-between;
		min-height: 3rem;
		padding: 0.25rem 1rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		background: var(--cds-layer-01, #f4f4f4);
	}
	li :global(.bx--checkbox-wrapper) {
		flex: 1 1 12rem;
		margin: 0;
	}
	.order {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
	}
	.order button {
		padding-inline: 0.75rem;
	}
	.rank {
		margin-right: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
</style>
