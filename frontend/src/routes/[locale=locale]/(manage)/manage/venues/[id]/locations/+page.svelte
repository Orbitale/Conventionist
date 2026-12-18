<script lang="ts">
	/** Agencement d'un lieu (FS LIEU-04 à LIEU-06, LIEU-10) : arbre étages → salles → stands. */
	import { page } from '$app/state';
	import LocationTree from '#lib/venues/LocationTree.svelte';
	import VenuePage from '#lib/venues/VenuePage.svelte';

	const venueId = $derived(page.params.id ?? '');
</script>

{#key venueId}
	<VenuePage {venueId} section="locations">
		<LocationTree {venueId} />
	</VenuePage>
{/key}
