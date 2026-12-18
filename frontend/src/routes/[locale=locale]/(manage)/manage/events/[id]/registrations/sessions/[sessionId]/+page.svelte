<script lang="ts">
	import { page } from '$app/state';
	import SessionAttendees from '#lib/registrations/SessionAttendees.svelte';

	const sessionId = $derived(page.params.sessionId ?? '');
</script>

{#key sessionId}<SessionAttendees {sessionId} />{/key}
