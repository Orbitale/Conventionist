<script lang="ts">
	/** Une proposition et ce qu'elle a obtenu (FS PROP-05). */
	import { _, locale } from 'svelte-i18n';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { MyProposal } from '#lib/account/types.ts';
	import { shortWhen } from '#lib/account/when.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { toneOf } from './status.ts';

	let { proposal, title }: { proposal: MyProposal; title: string } = $props();
</script>

<ItemCard {title} to={`/account/proposals/${proposal.id}`} testid="proposal" id={proposal.id}>
	{#snippet tags()}
		<StatusTag
			tone={toneOf(proposal.status)}
			label={$_(`activities.proposal.status.${proposal.status}`)}
			testid="proposal-status"
		/>
		{#if !proposal.eventAvailable}
			<StatusTag tone="neutral" label={$_('account.eventUnavailable')} />
		{/if}
	{/snippet}
	{#if proposal.sessions.length > 0}
		<ul class="sessions">
			{#each proposal.sessions as session (session.id)}
				<li>
					<AppLink to={`/account/sessions/${session.id}`} class="bx--link">
						{shortWhen(session, $locale ?? 'fr')}
					</AppLink>
					· {session.locationFullName}
					{#if session.status === 'cancelled'}
						<strong>({$_('activities.session.status.cancelled')})</strong>
					{/if}
				</li>
			{/each}
		</ul>
	{:else}
		<p class="meta">{$_(`activities.proposal.explain.${proposal.status}`)}</p>
	{/if}
	{#if proposal.organizerMessage}
		<p>
			<strong>{$_('activities.proposal.organizerMessage')}</strong>
			{proposal.organizerMessage}
		</p>
	{/if}
</ItemCard>

<style>
	.sessions {
		margin: 0.25rem 0 0;
		font-size: 0.875rem;
	}
	.sessions li {
		padding-block: 0.125rem;
	}
	.sessions :global(a) {
		display: inline-block;
		min-height: 1.5rem;
		line-height: 1.5rem;
		font-size: inherit;
	}
</style>
