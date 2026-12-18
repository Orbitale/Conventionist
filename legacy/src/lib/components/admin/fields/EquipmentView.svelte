<script lang="ts">
	import EquipmentList from '#lib/components/display/EquipmentList.svelte';
	import type { Equipment } from '#lib/types.ts';

	let { value }: { value: unknown } = $props();

	let equipment = $derived(
		value && typeof value === 'object' && !Array.isArray(value) ? (value as Equipment) : {}
	);
</script>

<EquipmentList {equipment} />
