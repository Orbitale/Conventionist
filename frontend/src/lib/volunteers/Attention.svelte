<script lang="ts">
	/** Ce qui attend une décision : candidatures, souhaits, demandes d'animateurs. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listShiftWishes } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import {
		listEventVolunteers,
		listVolunteerRequests
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';

	const workspace = useEvent();
	const total = async (load: Promise<unknown>) => collection(await load).totalItems;

	const query = createQuery(async () => {
		const id = workspace.id;
		const one = { itemsPerPage: 1 };
		const [people, wishes, requests] = await Promise.all([
			workspace.manager
				? total(api(listEventVolunteers(id, { ...one, status: 'pending' })))
				: Promise.resolve(0),
			total(api(listShiftWishes(id, { ...one, status: 'pending' }))),
			workspace.manager
				? total(api(listVolunteerRequests(id, { ...one, status: 'open' })))
				: Promise.resolve(0)
		]);
		return { people, wishes, requests };
	});
	const items = $derived(
		(['people', 'wishes', 'requests'] as const)
			.map((key) => ({ key, count: query.data?.[key] ?? 0 }))
			.filter(({ count }) => count > 0)
	);
</script>

<!-- Lecture accessoire : en échec, la page reste utilisable et n'en dit rien. -->
{#if items.length > 0}
	<nav aria-label={$_('volunteers.attention.label')} data-testid="attention">
		<span>{$_('volunteers.attention.label')}</span>
		<ul>
			{#each items as { key, count } (key)}
				<li>
					<AppLink to={`/manage/events/${workspace.id}/volunteers/${key}`}>
						{$_(`volunteers.attention.${key}`, { values: { count } })}
					</AppLink>
				</li>
			{/each}
		</ul>
	</nav>
{/if}

<style>
	nav {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1rem;
		align-items: center;
		margin-block: 1.5rem;
		padding: 0.5rem 1rem;
		border-left: 3px solid var(--cds-support-info, #0043ce);
		background: var(--cds-layer-01, #f4f4f4);
	}
	ul {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1.5rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 1.75rem;
		color: var(--cds-link-primary, #0f62fe);
	}
</style>
