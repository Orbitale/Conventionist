<script lang="ts">
	/** Bénévoles acceptés, vus d'un responsable d'équipe : sans coordonnées hors de ses équipes. */
	import { _, locale } from 'svelte-i18n';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchAccepted } from './api.ts';
	import ContactButton from './ContactButton.svelte';
	import { whenText } from './format.ts';
	import { isActive } from './staffing.ts';

	const workspace = useEvent();
	const zone = $derived(workspace.summary.timezone);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const query = createQuery(() => fetchAccepted(workspace.id));
</script>

<QueryView
	{query}
	isEmpty={(people) => people.length === 0}
	emptyTitle={$_('volunteers.people.empty')}
>
	{#snippet children(people)}
		<ul data-testid="lead-people">
			{#each people as person (person.id)}
				<li data-testid="lead-person">
					<strong>{person.name}</strong>
					{#if person.skills}<span>{person.skills}</span>{/if}
					<span>
						{person.availabilities.length === 0
							? $_('volunteers.fit.availability.undeclared')
							: person.availabilities.map((range) => whenText(range, zone, lang)).join(' · ')}
					</span>
					{#each person.assignments.filter(isActive) as assignment (assignment.id)}
						<span>{assignment.postName} · {whenText(assignment, zone, lang)}</span>
					{/each}
					{#if person.contactReadable}
						<ContactButton personId={person.id} name={person.name} />
					{/if}
				</li>
			{/each}
		</ul>
	{/snippet}
</QueryView>

<style>
	ul {
		max-width: 60rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-direction: column;
		align-items: flex-start;
		padding-block: 0.75rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		overflow-wrap: anywhere;
	}
	span {
		font-size: 0.875rem;
	}
</style>
