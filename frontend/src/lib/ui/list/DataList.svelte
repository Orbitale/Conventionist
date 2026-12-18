<script lang="ts" generics="T">
	/**
	 * Liste paginée (FS RT-06, RT-05) : recherche, tri, filtres et page dans l'URL, nombre total de
	 * résultats annoncé, états chargement / vide / erreur / hors ligne.
	 *
	 *     <DataList {list} {query} caption={$_('venues.title')} columns={[…]} rowKey={(v) => v.id}>
	 *       {#snippet cell(venue, column)}…{/snippet}
	 *       {#snippet filters()}<Select …/>{/snippet}
	 *     </DataList>
	 *
	 * Tableau HTML natif aux classes Carbon : en-têtes de tri en vrais boutons (`aria-sort`), zone
	 * défilante focalisable sur petit écran.
	 */
	import { Pagination, Search } from 'carbon-components-svelte';
	import ArrowDown from 'carbon-icons-svelte/lib/ArrowDown.svelte';
	import ArrowUp from 'carbon-icons-svelte/lib/ArrowUp.svelte';
	import ArrowsVertical from 'carbon-icons-svelte/lib/ArrowsVertical.svelte';
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import type { Query } from '#lib/api/query.svelte.ts';
	import ActionButton from '../ActionButton.svelte';
	import QueryView from '../states/QueryView.svelte';
	import type { HydraCollection } from './hydra.ts';
	import { PAGE_SIZES, type ListState } from './list-query.ts';

	type Column = {
		key: string;
		/** Libellé déjà traduit. */
		label: string;
		sortable?: boolean;
	};

	let {
		list,
		query,
		columns,
		caption,
		rowKey,
		cell,
		filters = undefined,
		rowActions = undefined,
		searchable = true,
		searchLabel = undefined,
		emptyTitle = undefined,
		emptyText = undefined,
		emptyActions = undefined
	}: {
		list: ListState;
		query: Query<HydraCollection<T>>;
		columns: Column[];
		/** Nom du tableau (légende, lue par les lecteurs d'écran). */
		caption: string;
		rowKey: (item: T) => string;
		cell: Snippet<[T, Column]>;
		/** Contrôles de filtre, reliés à `list.filters` / `list.setFilter`. */
		filters?: Snippet;
		/** Actions d'une ligne (dernière colonne). */
		rowActions?: Snippet<[T]>;
		searchable?: boolean;
		searchLabel?: string;
		/** État vide quand AUCUN critère n'est actif (« pas encore de lieu »). */
		emptyTitle?: string;
		emptyText?: string;
		emptyActions?: Snippet;
	} = $props();

	const total = $derived(query.data?.totalItems);

	function ariaSort(column: Column): 'ascending' | 'descending' | 'none' | undefined {
		if (!column.sortable) return undefined;
		if (list.sort !== column.key) return 'none';
		return list.direction === 'asc' ? 'ascending' : 'descending';
	}
</script>

<div class="data-list" data-testid="data-list">
	<div class="toolbar">
		{#if searchable}
			<div class="search">
				<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
				<Search
					size="lg"
					labelText={searchLabel ?? $_('ui.list.search')}
					placeholder={searchLabel ?? $_('ui.list.search')}
					closeButtonLabelText={$_('ui.list.clearSearch')}
					debounce={300}
					value={list.search}
					on:input={(event) => list.setSearch((event.target as HTMLInputElement).value)}
					on:clear={() => list.setSearch('')}
				/>
			</div>
		{/if}
		{#if filters}
			<div class="filters">{@render filters()}</div>
		{/if}
		{#if list.hasCriteria}
			<ActionButton kind="ghost" size="field" write={false} onclick={() => list.clearFilters()}>
				{$_('ui.list.reset')}
			</ActionButton>
		{/if}
	</div>

	<p class="total" role="status" data-testid="list-total">
		{#if total !== undefined}
			{$_('ui.list.total', { values: { count: total } })}
		{/if}
	</p>

	<QueryView
		{query}
		isEmpty={(data) => data.member.length === 0}
		emptyTitle={list.hasCriteria ? $_('ui.list.noMatch') : (emptyTitle ?? $_('ui.list.empty'))}
		emptyText={list.hasCriteria ? $_('ui.list.noMatchText') : emptyText}
		emptyActions={list.hasCriteria ? undefined : emptyActions}
	>
		{#snippet children(data)}
			<!-- svelte-ignore a11y_no_noninteractive_tabindex (zone défilante : atteignable au clavier) -->
			<div class="table-scroll" role="region" aria-label={caption} tabindex="0">
				<table class="bx--data-table bx--data-table--md">
					<caption class="bx--visually-hidden">{caption}</caption>
					<thead>
						<tr>
							{#each columns as column (column.key)}
								<th scope="col" aria-sort={ariaSort(column)}>
									{#if column.sortable}
										<button
											type="button"
											class="sort"
											onclick={() => list.toggleSort(column.key)}
											data-testid={`sort-${column.key}`}
										>
											<span>{column.label}</span>
											{#if list.sort !== column.key}
												<ArrowsVertical size={16} aria-hidden="true" />
											{:else if list.direction === 'asc'}
												<ArrowUp size={16} aria-hidden="true" />
											{:else}
												<ArrowDown size={16} aria-hidden="true" />
											{/if}
											<span class="bx--visually-hidden">
												{list.sort !== column.key
													? $_('ui.list.sortNone')
													: list.direction === 'asc'
														? $_('ui.list.sortAsc')
														: $_('ui.list.sortDesc')}
											</span>
										</button>
									{:else}
										<span class="plain">{column.label}</span>
									{/if}
								</th>
							{/each}
							{#if rowActions}
								<th scope="col"><span class="plain">{$_('ui.list.actions')}</span></th>
							{/if}
						</tr>
					</thead>
					<tbody>
						{#each data.member as item (rowKey(item))}
							<tr>
								{#each columns as column (column.key)}
									<td>{@render cell(item, column)}</td>
								{/each}
								{#if rowActions}
									<td class="row-actions">{@render rowActions(item)}</td>
								{/if}
							</tr>
						{/each}
					</tbody>
				</table>
			</div>

			<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
			<Pagination
				page={list.page}
				pageSize={list.pageSize}
				pageSizes={[...PAGE_SIZES]}
				totalItems={data.totalItems}
				forwardText={$_('ui.list.nextPage')}
				backwardText={$_('ui.list.previousPage')}
				itemsPerPageText={$_('ui.list.perPage')}
				itemRangeText={(min, max, count) =>
					$_('ui.list.range', { values: { min, max, total: count } })}
				pageRangeText={(_current, count) => $_('ui.list.pageRange', { values: { total: count } })}
				pageSelectLabelText={(count) => $_('ui.list.pageSelect', { values: { total: count } })}
				on:change={(event) => {
					// `change` : action de l'utilisateur seulement (pas une resynchronisation).
					const page = event.detail.page ?? list.page;
					const pageSize = event.detail.pageSize ?? list.pageSize;
					if (page !== list.page || pageSize !== list.pageSize) list.setPage(page, pageSize);
				}}
			/>
		{/snippet}
	</QueryView>
</div>

<style>
	.toolbar {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
		align-items: flex-end;
		margin-bottom: 0.75rem;
	}
	.search {
		flex: 1 1 16rem;
		max-width: 28rem;
	}
	.filters {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
		align-items: flex-end;
	}
	.total {
		min-height: 1.25rem;
		margin: 0 0 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.table-scroll {
		overflow-x: auto;
	}
	.table-scroll:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	table {
		width: 100%;
	}
	th {
		padding: 0;
		white-space: nowrap;
	}
	.plain {
		display: block;
		padding: 0.75rem 1rem;
	}
	.sort {
		display: flex;
		gap: 0.5rem;
		align-items: center;
		width: 100%;
		min-height: 2.5rem;
		padding: 0.5rem 1rem;
		border: 0;
		background: transparent;
		color: inherit;
		font: inherit;
		font-weight: 600;
		text-align: start;
		cursor: pointer;
	}
	.sort:hover {
		background: var(--cds-layer-hover, #e8e8e8);
	}
	.sort:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.sort :global(svg) {
		flex: none;
		fill: currentColor;
	}
	td {
		overflow-wrap: anywhere;
	}
	.row-actions {
		white-space: nowrap;
	}
</style>
