<script lang="ts">
	/** File des propositions (FS PROP-07) : l'API classe les envoyées puis les retenues en tête. */
	import { Select, SelectItem, Tag } from 'carbon-components-svelte';
	import { MediaQuery } from 'svelte/reactivity';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listEventProposals } from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import type { ProposalForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { remainingSessions, STATUS_COLORS } from '#lib/proposals/rules.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import DataList from '#lib/ui/list/DataList.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import { useListState } from '#lib/ui/list/use-list-state.svelte.ts';

	const workspace = useEvent();
	const uid = $props.id();
	const base = $derived(`/manage/events/${workspace.id}/proposals`);
	const STATUSES = ['submitted', 'shortlisted', 'placed', 'declined', 'withdrawn'] as const;

	const list = useListState({ filters: ['status'] });
	const proposals = createQuery(async () =>
		collection<ProposalForManagerJsonld>(
			await api(
				listEventProposals(
					workspace.id,
					list.apiParams('search') as Parameters<typeof listEventProposals>[1]
				)
			)
		)
	);

	/** Sur téléphone, deux colonnes : les animateurs passent sous le nom de l'activité. */
	const wide = new MediaQuery('(min-width: 42rem)', true);
	const columns = $derived([
		{ key: 'activity', label: $_('proposals.columns.activity') },
		...(wide.current ? [{ key: 'hosts', label: $_('proposals.columns.hosts') }] : []),
		{ key: 'status', label: $_('proposals.columns.status') },
		...(wide.current
			? [
					{ key: 'sessions', label: $_('proposals.columns.sessions') },
					{ key: 'date', label: $_('proposals.columns.date') }
				]
			: [])
	]);
</script>

<EventPage title={$_('proposals.title')} section="proposals">
	<DataList
		{list}
		query={proposals}
		caption={$_('proposals.title')}
		{columns}
		rowKey={(proposal) => proposal.id}
		searchLabel={$_('proposals.search')}
		emptyTitle={$_('proposals.empty')}
		emptyText={workspace.event.proposalsOpen
			? $_('proposals.emptyOpen')
			: $_('proposals.emptyClosed')}
	>
		{#snippet filters()}
			<Select
				id="{uid}-status"
				labelText={$_('proposals.columns.status')}
				bind:selected={
					() => list.filters.status ?? '', (value) => list.setFilter('status', String(value))
				}
			>
				<SelectItem value="" text={$_('proposals.allStatuses')} />
				{#each STATUSES as value (value)}
					<SelectItem {value} text={$_(`proposals.status.${value}`)} />
				{/each}
			</Select>
		{/snippet}
		{#snippet cell(proposal, column)}
			{#if column.key === 'activity'}
				<AppLink to={`${base}/${proposal.id}`} data-testid="proposal-link">
					{proposal.activityName}
				</AppLink>
				<span class="type">{$_(`site.types.${proposal.activityType}`)}</span>
				{#if !wide.current}<span class="type">{proposal.hosts.join(', ')}</span>{/if}
			{:else if column.key === 'hosts'}
				{proposal.hosts.join(', ')}
			{:else if column.key === 'status'}
				<Tag type={STATUS_COLORS[proposal.status]}>{$_(`proposals.status.${proposal.status}`)}</Tag>
			{:else if column.key === 'sessions'}
				{proposal.desiredSessionCount - remainingSessions(proposal)} / {proposal.desiredSessionCount}
			{:else}
				{formatDate(proposal.createdAt, $locale ?? DEFAULT_LOCALE, workspace.event.timezone)}
			{/if}
		{/snippet}
	</DataList>
</EventPage>

<style>
	.type {
		display: block;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.75rem;
	}
</style>
