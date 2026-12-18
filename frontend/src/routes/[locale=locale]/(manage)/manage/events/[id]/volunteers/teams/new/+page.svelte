<script lang="ts">
	/** Nouvelle équipe bénévole. */
	import { _ } from 'svelte-i18n';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import TeamForm from '#lib/volunteers/TeamForm.svelte';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const workspace = useEvent();
</script>

<VolunteersPage
	title={$_('volunteers.teams.new')}
	crumbs={[{ label: $_('volunteers.nav.teams'), to: '/volunteers/teams' }]}
	managerOnly
>
	<ReadOnly>
		<TeamForm
			onsaved={async (team) => {
				notifySuccess($_('volunteers.teams.created', { values: { name: team.name } }));
				await navigate(`/manage/events/${workspace.id}/volunteers/teams/${team.id}`);
			}}
		/>
	</ReadOnly>
</VolunteersPage>
