<script lang="ts">
	import type { Equipment } from '#lib/types.ts';
	import ItemList from './ItemList.svelte';

	let { equipment }: { equipment: Equipment } = $props();

	let items = $derived(
		Object.entries(equipment ?? {}).map(([name, quantity]) => ({ label: `${name} = ${quantity}` }))
	);
</script>

<ItemList {items} />
