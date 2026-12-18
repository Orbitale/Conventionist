<script lang="ts">
	import { page } from '$app/state';
	import VolunteeringPage from '#lib/components/volunteering/VolunteeringPage.svelte';
</script>

{#key page.params.eventId}
	<VolunteeringPage eventId={page.params.eventId ?? ''} />
{/key}
