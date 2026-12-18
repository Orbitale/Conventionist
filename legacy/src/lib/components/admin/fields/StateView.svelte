<script lang="ts">
	import StateBadge from '#lib/components/display/StateBadge.svelte';
	import { SCHEDULED_ACTIVITY_STATES, type ScheduledActivityState } from '#lib/types.ts';

	let { value, operation }: { value: unknown; operation?: { name: string } } = $props();

	let state = $derived(
		SCHEDULED_ACTIVITY_STATES.includes(value as ScheduledActivityState)
			? (value as ScheduledActivityState)
			: null
	);
</script>

{#if state}
	<StateBadge {state} long={operation?.name === 'view'} />
{/if}
