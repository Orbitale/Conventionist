<script lang="ts">
	/** Responsables d'une équipe (FS BENO-01, ROL-04). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { removeTeamLead } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import PeoplePanel from '#lib/invitations/PeoplePanel.svelte';
	import { volunteerErrors } from './errors.ts';
	import type { Team } from './types.ts';

	let { team, onchange }: { team: Team; onchange: () => void | Promise<void> } = $props();
</script>

<PeoplePanel
	type="team_lead"
	targetId={team.id}
	load={() => Promise.resolve(team.leads.map(({ id, displayName }) => ({ id, name: displayName })))}
	texts={{
		intro: $_('volunteers.leads.intro'),
		empty: $_('volunteers.leads.none'),
		inviteTitle: $_('volunteers.leads.invite'),
		inviteHelp: $_('volunteers.leads.inviteHelp')
	}}
	removal={({ name }) => ({
		title: $_('volunteers.leads.removeTitle', { values: { name } }),
		message: $_('volunteers.leads.removeText', { values: { team: team.name } }),
		done: $_('volunteers.leads.removed', { values: { name } })
	})}
	remove={({ id }) => api(removeTeamLead(id))}
	onremoved={onchange}
	notifyError={volunteerErrors.notify}
	submitting={volunteerErrors.submitting}
	headingLevel={3}
/>
