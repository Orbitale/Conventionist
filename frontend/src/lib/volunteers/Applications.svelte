<script lang="ts">
	/** File des candidatures à traiter : une carte par personne, la plus ancienne d'abord (BENO-06). */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listEventVolunteers } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { acceptPerson } from './accept.ts';
	import DecisionModal from './DecisionModal.svelte';
	import PersonFacts from './PersonFacts.svelte';
	import type { Person } from './types.ts';

	const workspace = useEvent();
	const query = createQuery(async () => {
		const id = workspace.id;
		const people = await fetchAll<Person>((paging) =>
			api(listEventVolunteers(id, { ...paging, status: 'pending' }))
		);
		return people.sort((a, b) => Date.parse(a.createdAt) - Date.parse(b.createdAt));
	});

	let busy = $state<string>();
	let deciding = $state.raw<{ person: Person; decision: 'accept' | 'decline' }>();

	async function accept(person: Person) {
		busy = person.id;
		try {
			if (await acceptPerson(person)) await query.reload();
		} finally {
			busy = undefined;
		}
	}
</script>

<QueryView
	{query}
	isEmpty={(people) => people.length === 0}
	emptyTitle={$_('volunteers.people.queueEmpty')}
	emptyText={$_('volunteers.people.queueEmptyText')}
>
	{#snippet children(people)}
		<ReadOnly>
			<ul data-testid="applications">
				{#each people as person (person.id)}
					<li data-testid="application" data-person={person.id}>
						<div class="head">
							<h2>
								<AppLink to={`/manage/events/${workspace.id}/volunteers/people/${person.id}`}>
									{person.name}
								</AppLink>
							</h2>
							<span>
								{$_('volunteers.people.since', {
									values: { date: formatDate(person.createdAt, $locale ?? DEFAULT_LOCALE) }
								})}
							</span>
						</div>
						<PersonFacts {person} withWishes />
						<div class="actions">
							<ActionButton
								size="field"
								loading={busy === person.id}
								disabled={busy !== undefined}
								onclick={() => void accept(person)}
								testid="person-accept"
							>
								{$_('volunteers.people.accept')}
								<span class="bx--visually-hidden">: {person.name}</span>
							</ActionButton>
							<ActionButton
								kind="ghost"
								size="field"
								disabled={busy !== undefined}
								onclick={() => (deciding = { person, decision: 'accept' })}
								testid="person-accept-message"
							>
								{$_('volunteers.people.acceptWithMessage')}
								<span class="bx--visually-hidden">: {person.name}</span>
							</ActionButton>
							<ActionButton
								kind="danger-tertiary"
								size="field"
								onclick={() => (deciding = { person, decision: 'decline' })}
								testid="person-decline"
							>
								{$_('volunteers.people.decline')}
								<span class="bx--visually-hidden">: {person.name}</span>
							</ActionButton>
						</div>
					</li>
				{/each}
			</ul>
		</ReadOnly>
	{/snippet}
</QueryView>

{#if deciding}
	<DecisionModal
		{...deciding}
		onclose={() => (deciding = undefined)}
		ondone={() => query.reload()}
	/>
{/if}

<style>
	ul {
		max-width: 60rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		margin-bottom: 1rem;
		padding: 1rem;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.head {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1rem;
		align-items: baseline;
		justify-content: space-between;
		margin-bottom: 0.75rem;
	}
	.head span {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	h2 {
		font-size: 1.125rem;
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	h2 :global(a) {
		color: var(--cds-link-primary, #0f62fe);
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-top: 1rem;
	}
</style>
