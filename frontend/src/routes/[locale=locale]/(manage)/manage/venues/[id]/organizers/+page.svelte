<script lang="ts">
	/** Organisateurs autorisés à créer des évènements sur le lieu (FS LIEU-11). */
	import { page } from '$app/state';
	import MembersPanel from '#lib/venues/MembersPanel.svelte';
	import VenuePage from '#lib/venues/VenuePage.svelte';

	const venueId = $derived(page.params.id ?? '');
</script>

{#key venueId}
	<VenuePage {venueId} section="organizers">
		{#snippet children(venue)}
			<MembersPanel {venueId} venueName={venue.name} kind="organizer" />
		{/snippet}
	</VenuePage>
{/key}
