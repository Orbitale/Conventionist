<script lang="ts">
	import { page } from '$app/state';
	import MyVolunteeringPage from '#lib/components/volunteering/MyVolunteeringPage.svelte';
</script>

{#key page.params.slug}
	<MyVolunteeringPage slug={page.params.slug ?? ''} />
{/key}
