<script lang="ts">
	import { page } from '$app/state';
	import SubmitActivityPage from '#lib/components/public/SubmitActivityPage.svelte';
	import type { PageProps } from './$types';

	let { data }: PageProps = $props();
</script>

{#key page.params.id}
	<SubmitActivityPage timeSlotId={page.params.id ?? ''} initial={data.initial} />
{/key}
