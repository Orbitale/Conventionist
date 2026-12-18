<script lang="ts">
	import { page } from '$app/state';
	import { parseStates } from '#lib/admin/calendar.ts';
	import CalendarPage from '#lib/components/calendar/CalendarPage.svelte';

	let states = $derived(parseStates(page.url.searchParams));
</script>

{#key page.params.eventId}
	<CalendarPage eventId={page.params.eventId ?? ''} {states} />
{/key}
