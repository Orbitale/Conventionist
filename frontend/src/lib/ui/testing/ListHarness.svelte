<script lang="ts">
	/** Banc d'essai des tests de composant de la liste (jamais importé par une page). */
	import { createQuery } from '#lib/api/query.svelte.ts';
	import DataList from '../list/DataList.svelte';
	import type { HydraCollection } from '../list/hydra.ts';
	import { createListState, toApiParams, type ListDefinition } from '../list/list-query.ts';

	type Row = { id: string; name: string; capacity: number };

	let {
		load,
		initialSearch = ''
	}: {
		load: (params: Record<string, string | number>) => Promise<HydraCollection<Row>>;
		initialSearch?: string;
	} = $props();

	const definition: ListDefinition = {
		filters: ['kind'],
		sortable: ['name', 'capacity'],
		defaultSort: { field: 'name', direction: 'asc' }
	};

	// svelte-ignore state_referenced_locally
	let search = $state(initialSearch);
	const list = createListState(definition, {
		url: () => ({ search }),
		navigate: (next) => (search = next)
	});
	const query = createQuery(() => load(toApiParams(list)));
</script>

<output data-testid="url">{search}</output>
<DataList
	{list}
	{query}
	caption="Salles"
	columns={[
		{ key: 'name', label: 'Nom', sortable: true },
		{ key: 'capacity', label: 'Capacité', sortable: true }
	]}
	rowKey={(row) => row.id}
	emptyTitle="Aucune salle pour l’instant"
>
	{#snippet cell(row, column)}
		{column.key === 'name' ? row.name : row.capacity}
	{/snippet}
</DataList>
