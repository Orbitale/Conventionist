<script lang="ts">
	/** Gestionnaires du lieu (FS LIEU-07, ROL-04). */
	import { page } from '$app/state';
	import MembersPanel from '#lib/venues/MembersPanel.svelte';
	import VenuePage from '#lib/venues/VenuePage.svelte';

	const venueId = $derived(page.params.id ?? '');
</script>

{#key venueId}
	<VenuePage {venueId} section="managers">
		{#snippet children(venue)}
			<MembersPanel {venueId} venueName={venue.name} kind="manager" />
		{/snippet}
	</VenuePage>
{/key}
