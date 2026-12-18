<script lang="ts">
	import BoolBadge from '#lib/components/display/BoolBadge.svelte';

	let { value }: { value: unknown } = $props();
</script>

<BoolBadge value={!!value} />
