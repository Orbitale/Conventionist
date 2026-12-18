<script lang="ts">
	import type { Snippet } from 'svelte';
	import { page } from '$app/state';
	import EventLayout from '#lib/events/EventLayout.svelte';

	let { children }: { children: Snippet } = $props();
	const eventId = $derived(page.params.id ?? '');
</script>

{#key eventId}
	<EventLayout {eventId}>{@render children()}</EventLayout>
{/key}
