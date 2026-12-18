<script lang="ts">
	/**
	 * Journal du lieu (FS LIEU-12) : ajouts et retraits de gestionnaires et d'organisateurs autorisés,
	 * publications de plans, duplications.
	 */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { listVenueAuditLogs } from '#lib/api/generated/endpoints/scoped-audit-log-entry/scoped-audit-log-entry.ts';
	import ScopedJournal from '#lib/instance/ScopedJournal.svelte';
	import VenuePage from '#lib/venues/VenuePage.svelte';

	const venueId = $derived(page.params.id ?? '');
</script>

{#key venueId}
	<VenuePage {venueId} section="journal">
		<ScopedJournal
			load={(range) => api(listVenueAuditLogs(venueId, range))}
			title={$_('venues.sections.journal')}
			emptyTitle={$_('venues.journal.empty')}
			testid="venue-journal"
		/>
	</VenuePage>
{/key}
