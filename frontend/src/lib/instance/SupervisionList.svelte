<script lang="ts">
	/**
	 * Tous les lieux ou tous les évènements de l'instance (FS INST-06). La réattribution se fait par
	 * invitation, sur la page des gestionnaires de l'objet.
	 */
	import { Checkbox, Search, Tag } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import type { Query } from '#lib/api/query.svelte.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { useListState } from '#lib/ui/list/use-list-state.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { supervise, type Supervised } from './supervision.ts';

	let { query, emptyTitle }: { query: Query<Supervised[]>; emptyTitle: string } = $props();

	// Recherche et filtre dans l'URL (RT-06) ; la liste entière est déjà chargée.
	const list = useListState({ filters: ['orphans'] });
	const orphansOnly = $derived(list.filters.orphans === '1');
</script>

<QueryView {query} isEmpty={(items) => items.length === 0} {emptyTitle}>
	{#snippet children(items)}
		{const shown = $derived(supervise(items, { search: list.search, orphansOnly }))}
		<div class="filters">
			<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
			<Search
				value={list.search}
				debounce={300}
				closeButtonLabelText={$_('ui.list.clearSearch')}
				on:input={(event) => list.setSearch((event.target as HTMLInputElement).value)}
				on:clear={() => list.setSearch('')}
				labelText={$_('instance.supervision.search')}
				placeholder={$_('instance.supervision.search')}
			/>
			<Checkbox
				bind:checked={() => orphansOnly, (checked) => list.setFilter('orphans', checked ? '1' : '')}
				labelText={$_('instance.supervision.orphansOnly')}
				data-testid="supervision-orphans"
			/>
		</div>
		<p role="status" class="muted" data-testid="supervision-count">
			{$_('instance.supervision.count', { values: { count: shown.length } })}
		</p>
		<ul data-testid="supervision">
			{#each shown as item (item.id)}
				<li data-testid="supervised" data-id={item.id}>
					<div class="what">
						<AppLink to={item.to} class="bx--link">{item.name}</AppLink>
						<p class="muted">{item.details.join(' · ')}</p>
					</div>
					<div class="managers">
						{#if item.activeManagers === 0}
							<Tag type="red">{$_('instance.supervision.orphan')}</Tag>
						{:else}
							<span>
								{$_('instance.supervision.managers', { values: { count: item.activeManagers } })}
							</span>
						{/if}
						<AppLink to={item.managersTo} class="bx--link" data-testid="supervised-invite">
							{$_('instance.supervision.invite')}
							<span class="bx--visually-hidden">: {item.name}</span>
						</AppLink>
					</div>
				</li>
			{/each}
		</ul>
	{/snippet}
</QueryView>

<style>
	.filters {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 2rem;
		align-items: center;
		max-width: 60rem;
		margin-bottom: 1rem;
	}
	.filters > :global(.bx--search) {
		flex: 1 1 16rem;
	}
	.filters > :global(.bx--checkbox-wrapper) {
		flex: none;
	}
	.muted {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	ul {
		max-width: 60rem;
		margin: 0.5rem 0 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 2rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 0.75rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.what {
		flex: 1 1 16rem;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	li :global(a) {
		display: inline-block;
		min-height: 1.5rem;
		font-size: 1rem;
	}
	.managers {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1rem;
		align-items: center;
		font-size: 0.875rem;
	}
</style>
