<script lang="ts">
	/** Une équipe : son nom, sa couleur, ses responsables. */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { deleteVolunteerTeam } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { navigate } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchTeams } from '#lib/volunteers/api.ts';
	import { volunteerErrors } from '#lib/volunteers/errors.ts';
	import NotFoundNotice from '#lib/volunteers/NotFoundNotice.svelte';
	import TeamForm from '#lib/volunteers/TeamForm.svelte';
	import TeamLeads from '#lib/volunteers/TeamLeads.svelte';
	import type { Team } from '#lib/volunteers/types.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const workspace = useEvent();
	const query = createQuery(() => fetchTeams(workspace.id));
	const team = $derived(query.data?.find(({ id }) => id === page.params.teamId));

	async function destroy(target: Team) {
		if (!(await confirmDeletion(target.name))) return;
		try {
			await api(deleteVolunteerTeam(target.id));
			notifySuccess($_('volunteers.teams.deleted', { values: { name: target.name } }));
			await navigate(`/manage/events/${workspace.id}/volunteers/teams`);
		} catch (error) {
			volunteerErrors.notify(error);
		}
	}
</script>

<VolunteersPage
	title={team?.name ?? $_('volunteers.teams.edit')}
	crumbs={[{ label: $_('volunteers.nav.teams'), to: '/volunteers/teams' }]}
	managerOnly
>
	<QueryView {query}>
		{#if !team}
			<NotFoundNotice />
		{:else}
			<ReadOnly>
				{#key team.version}
					<TeamForm
						{team}
						onsaved={async () => {
							notifySuccess($_('volunteers.teams.saved'));
							await query.reload();
						}}
						onreload={() => query.reload()}
					/>
				{/key}
				<section aria-labelledby="leads-title">
					<h2 id="leads-title">{$_('volunteers.leads.title')}</h2>
					<TeamLeads {team} onchange={() => query.reload()} />
				</section>
				<section aria-labelledby="delete-title">
					<h2 id="delete-title">{$_('volunteers.teams.deleteTitle')}</h2>
					<p>{$_('volunteers.teams.deleteText')}</p>
					<ActionButton
						kind="danger-tertiary"
						size="field"
						onclick={() => void destroy(team)}
						testid="team-delete"
					>
						{$_('volunteers.teams.delete')}
					</ActionButton>
				</section>
			</ReadOnly>
		{/if}
	</QueryView>
</VolunteersPage>

<style>
	section {
		margin-block: 2.5rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	p {
		margin-bottom: 0.75rem;
		color: var(--cds-text-secondary, #525252);
	}
</style>
