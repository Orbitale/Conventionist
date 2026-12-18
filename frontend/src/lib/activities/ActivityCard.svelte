<script lang="ts">
	/** Une activité et où elle en est, évènement par évènement (FS PROP-01). */
	import { _ } from 'svelte-i18n';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { MyActivity, MyProposal } from '#lib/account/types.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { toneOf } from './status.ts';

	let { activity, proposals }: { activity: MyActivity; proposals: readonly MyProposal[] } =
		$props();
	const others = $derived(activity.hosts.filter(({ self }) => !self));
</script>

<ItemCard
	title={activity.name}
	to={`/account/activities/${activity.id}`}
	testid="activity"
	id={activity.id}
>
	{#snippet tags()}
		{#if activity.pendingUpdateCount > 0}
			<StatusTag tone="info" label={$_('activities.updates.pendingTag')} />
		{/if}
	{/snippet}
	<p class="meta">
		{$_(`site.types.${activity.type}`)}
		{#if others.length > 0}
			· {$_('activities.with', {
				values: { names: others.map(({ displayName }) => displayName).join(', ') }
			})}
		{/if}
	</p>
	{#if proposals.length > 0}
		<ul>
			{#each proposals as proposal (proposal.id)}
				<li>
					<AppLink to={`/account/proposals/${proposal.id}`} class="bx--link">
						{proposal.eventName}
					</AppLink>
					<StatusTag
						tone={toneOf(proposal.status)}
						label={$_(`activities.proposal.status.${proposal.status}`)}
					/>
				</li>
			{/each}
		</ul>
	{:else}
		<p>{$_('activities.neverProposed')}</p>
	{/if}
</ItemCard>

<style>
	ul {
		margin: 0.5rem 0 0;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 0.75rem;
		align-items: center;
		padding-block: 0.25rem;
	}
</style>
