<script lang="ts">
	/** Journal de l'évènement (FS EVT-15). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listEventAuditLogs } from '#lib/api/generated/endpoints/scoped-audit-log-entry/scoped-audit-log-entry.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import ScopedJournal from '#lib/instance/ScopedJournal.svelte';

	const workspace = useEvent();
</script>

<EventPage title={$_('events.journal.title')} section="settings">
	<ScopedJournal
		load={(range) => api(listEventAuditLogs(workspace.id, range))}
		title={$_('events.journal.title')}
		emptyTitle={$_('events.journal.empty')}
		timeZone={workspace.event.timezone}
		testid="event-journal"
	/>
</EventPage>
