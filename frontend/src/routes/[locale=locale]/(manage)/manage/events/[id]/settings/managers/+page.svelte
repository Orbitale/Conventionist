<script lang="ts">
	/** Gestionnaires de l'évènement (FS EVT-08). */
	import { _ } from 'svelte-i18n';
	import EventPage from '#lib/events/EventPage.svelte';
	import ManagersPanel from '#lib/events/ManagersPanel.svelte';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';

	const workspace = useEvent();
</script>

<EventPage title={$_('events.managers.title')} section="settings">
	<ReadOnly>
		<ManagersPanel eventId={workspace.id} eventName={workspace.event.name} />
	</ReadOnly>
</EventPage>
