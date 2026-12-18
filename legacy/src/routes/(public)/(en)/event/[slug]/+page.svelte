<script lang="ts">
	import { page } from '$app/state';
	import EventPage from '#lib/components/public/EventPage.svelte';
	import type { PageProps } from './$types';

	let { data }: PageProps = $props();
</script>

{#key page.params.slug}
	<EventPage slug={page.params.slug ?? ''} initial={data.initial} />
{/key}
