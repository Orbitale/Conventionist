<script lang="ts">
	/** Bénévoles : la file des candidatures d'abord, puis chaque statut (FS BENO-06). */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { navigate, setParams } from '#lib/events/navigate.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import Applications from '#lib/volunteers/Applications.svelte';
	import LeadPeople from '#lib/volunteers/LeadPeople.svelte';
	import PeopleTable from '#lib/volunteers/PeopleTable.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import Segmented from '#lib/volunteers/Segmented.svelte';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const STATUSES = [
		'pending',
		'accepted',
		'declined',
		'withdrawn',
		'pending_confirmation'
	] as const;

	const workspace = useEvent();
	const status = $derived(
		STATUSES.find((name) => name === page.url.searchParams.get('status')) ?? 'pending'
	);
</script>

<VolunteersPage
	title={workspace.manager ? $_('volunteers.people.title') : $_('volunteers.nav.peopleLead')}
>
	{#snippet actions()}
		{#if workspace.manager && !workspace.readonly}
			<ActionButton
				onclick={() => void navigate(`/manage/events/${workspace.id}/volunteers/people/new`)}
			>
				{$_('volunteers.people.add')}
			</ActionButton>
		{/if}
	{/snippet}
	{#if workspace.manager}
		<div class="status">
			<Segmented
				label={$_('volunteers.people.status')}
				options={STATUSES.map((name) => ({
					value: name,
					label: $_(`volunteers.people.filter.${name}`)
				}))}
				value={status}
				onchange={(next) =>
					void setParams({ status: next === 'pending' ? undefined : next, page: undefined })}
				testid="people-status"
			/>
		</div>
		{#if status === 'pending'}
			<Applications />
		{:else}
			{#key status}<PeopleTable {status} />{/key}
		{/if}
	{:else}
		<LeadPeople />
	{/if}
</VolunteersPage>

<style>
	.status {
		margin-bottom: 1.5rem;
	}
</style>
