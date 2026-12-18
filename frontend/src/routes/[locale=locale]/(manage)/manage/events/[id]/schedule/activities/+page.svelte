<script lang="ts">
	/** Activités de l'organisation (FS PROG-05) : liste, modification, suppression si sans séance. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		deleteOrganizationActivity,
		listOrganizationActivities
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import type { OrganizationActivityJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import { notifyEventError } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import OrganizationActivityForm from '#lib/schedule/OrganizationActivityForm.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	const activities = createQuery(() =>
		fetchAll<OrganizationActivityJsonld>((range) =>
			api(listOrganizationActivities(workspace.id, range))
		)
	);
	let editing = $state<string>();

	async function remove(activity: OrganizationActivityJsonld) {
		if (!(await confirmDeletion(activity.name))) return;
		try {
			await api(deleteOrganizationActivity(activity.id));
			notifySuccess($_('schedule.activity.deleted', { values: { name: activity.name } }));
			await activities.reload();
		} catch (error) {
			notifyEventError(error);
		}
	}
</script>

<EventPage title={$_('schedule.activity.listTitle')} section="schedule">
	<p class="hint">{$_('schedule.activity.intro')}</p>
	<QueryView
		query={activities}
		isEmpty={(list) => list.length === 0}
		emptyTitle={$_('schedule.activity.empty')}
		emptyText={$_('schedule.activity.emptyText')}
	>
		{#snippet children(list)}
			<ul data-testid="organization-activities">
				{#each list as activity (activity.id)}
					<li>
						{#if editing === activity.id}
							<OrganizationActivityForm
								{activity}
								onclose={() => (editing = undefined)}
								onsaved={async () => {
									editing = undefined;
									await activities.reload();
								}}
							/>
						{:else}
							<div class="who">
								<h2>{activity.name}</h2>
								<span class="meta">
									{[
										$_(`site.types.${activity.type}`),
										activity.hostDisplayName,
										$_('schedule.activity.sessions', { values: { count: activity.sessionCount } })
									]
										.filter(Boolean)
										.join(' · ')}
								</span>
							</div>
							{#if !workspace.readonly}
								<div class="row-actions">
									<ActionButton
										kind="ghost"
										size="small"
										onclick={() => (editing = activity.id)}
										testid="activity-edit"
									>
										{$_('schedule.activity.edit')}<span class="bx--visually-hidden">
											&nbsp;{activity.name}
										</span>
									</ActionButton>
									{#if activity.sessionCount === 0}
										<ActionButton
											kind="danger-tertiary"
											size="small"
											onclick={() => void remove(activity)}
											testid="activity-delete"
										>
											{$_('schedule.delete.action')}<span class="bx--visually-hidden">
												&nbsp;{activity.name}
											</span>
										</ActionButton>
									{/if}
								</div>
							{/if}
						{/if}
					</li>
				{/each}
			</ul>
		{/snippet}
	</QueryView>
</EventPage>

<style>
	.hint {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
	ul {
		max-width: 44rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		justify-content: space-between;
		padding: 0.75rem 1rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		background: var(--cds-layer-01, #f4f4f4);
	}
	li > :global(form) {
		flex: 1;
		min-width: 0;
	}
	.who {
		min-width: 0;
		overflow-wrap: anywhere;
	}
	h2 {
		font-size: 1rem;
		font-weight: 600;
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.row-actions {
		display: flex;
		gap: 0.5rem;
	}
</style>
