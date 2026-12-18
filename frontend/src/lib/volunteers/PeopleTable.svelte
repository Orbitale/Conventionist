<script lang="ts">
	/** Bénévoles d'un évènement selon leur statut : recherche, équipe, sans affectation (BENO-06). */
	import { Checkbox, Select, SelectItem } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listEventVolunteers } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import type { ListEventVolunteersStatus } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import DataList from '#lib/ui/list/DataList.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { useListState } from '#lib/ui/list/use-list-state.svelte.ts';
	import { fetchTeams } from './api.ts';
	import { hoursText } from './format.ts';
	import { isActive } from './staffing.ts';
	import type { Person } from './types.ts';

	let { status }: { status: ListEventVolunteersStatus } = $props();

	const uid = $props.id();
	const workspace = useEvent();
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const list = useListState({ filters: ['teamId', 'unassigned'] });
	const teams = createQuery(() => fetchTeams(workspace.id));
	const query = createQuery(async () => {
		const { page, itemsPerPage, search, teamId, unassigned } = list.apiParams('search');
		return collection<Person>(
			await api(
				listEventVolunteers(workspace.id, {
					page: Number(page),
					itemsPerPage: Number(itemsPerPage),
					status,
					...(search ? { search: String(search) } : {}),
					...(teamId ? { teamId: String(teamId) } : {}),
					...(unassigned ? { unassigned: true } : {})
				})
			)
		);
	});
	const accepted = $derived(status === 'accepted');
</script>

<DataList
	{list}
	{query}
	caption={$_('volunteers.people.title')}
	searchLabel={$_('volunteers.people.search')}
	columns={[
		{ key: 'name', label: $_('volunteers.people.name') },
		...(accepted
			? [
					{ key: 'shifts', label: $_('volunteers.people.shifts') },
					{ key: 'hours', label: $_('volunteers.people.hours') }
				]
			: []),
		{ key: 'contact', label: $_('volunteers.people.contact') }
	]}
	rowKey={(person) => person.id}
	emptyTitle={$_('volunteers.people.empty')}
>
	{#snippet filters()}
		{#if accepted}
			<Select
				id="{uid}-team"
				labelText={$_('volunteers.planning.team')}
				bind:selected={
					() => list.filters.teamId ?? '', (value) => list.setFilter('teamId', String(value))
				}
			>
				<SelectItem value="" text={$_('volunteers.planning.allTeams')} />
				{#each teams.data ?? [] as team (team.id)}<SelectItem
						value={team.id}
						text={team.name}
					/>{/each}
			</Select>
			<Checkbox
				id="{uid}-unassigned"
				labelText={$_('volunteers.people.unassigned')}
				bind:checked={
					() => list.filters.unassigned === '1',
					(checked) => list.setFilter('unassigned', checked ? '1' : '')
				}
			/>
		{/if}
	{/snippet}
	{#snippet cell(person, column)}
		{#if column.key === 'name'}
			<div class="name">
				<AppLink to={`/manage/events/${workspace.id}/volunteers/people/${person.id}`}>
					{person.name}
				</AppLink>
				{#if person.deletionRequested}
					<br />{$_('volunteers.people.deletionRequestedShort')}
				{/if}
			</div>
		{:else if column.key === 'shifts'}
			{person.assignments.filter(isActive).length}
		{:else if column.key === 'hours'}
			<span class="hours">
				{$_('volunteers.people.hoursOf', {
					values: {
						planned: hoursText(person.plannedHours, lang),
						done: hoursText(person.doneHours, lang)
					}
				})}
			</span>
		{:else}
			{[person.email, person.phone].filter(Boolean).join(' · ') || '–'}
		{/if}
	{/snippet}
</DataList>

<style>
	.name {
		min-width: 10rem;
	}
	/* Carbon grise la ligne survolée : le lien doit y rester lisible. */
	:global(tr:hover) .name :global(a) {
		color: var(--cds-link-primary-hover, #0043ce);
	}
	.hours {
		white-space: nowrap;
	}
</style>
