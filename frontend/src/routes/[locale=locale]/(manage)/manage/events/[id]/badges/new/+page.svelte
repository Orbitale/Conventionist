<script lang="ts">
	/** Nouvelle liste de badges libre : STAFF, Sécurité, Presse… (FS BADGE-01). */
	import { _ } from 'svelte-i18n';
	import BadgesPage from '#lib/badges/BadgesPage.svelte';
	import TypeForm from '#lib/badges/TypeForm.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';

	const workspace = useEvent();
</script>

<BadgesPage title={$_('badges.type.new')}>
	<ReadOnly>
		<TypeForm
			onsaved={async (type) => {
				notifySuccess($_('badges.type.created', { values: { name: type.name } }));
				await navigate(`/manage/events/${workspace.id}/badges/${type.id}`);
			}}
		/>
	</ReadOnly>
</BadgesPage>
