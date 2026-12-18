<script lang="ts">
	import { page } from '$app/state';
	import RegisterAttendeePage from '#lib/components/public/RegisterAttendeePage.svelte';
	import type { PageProps } from './$types';

	let { data }: PageProps = $props();
</script>

{#key page.params.id}
	<RegisterAttendeePage scheduledActivityId={page.params.id ?? ''} initial={data.initial} />
{/key}
