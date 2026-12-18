<script lang="ts">
	/** Équipes et postes (FS BENO-01) : qui fait quoi, où, et ce que voit le public. */
	import ArrowDown from 'carbon-icons-svelte/lib/ArrowDown.svelte';
	import ArrowUp from 'carbon-icons-svelte/lib/ArrowUp.svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { moveVolunteerPost } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchPosts, fetchTeams } from '#lib/volunteers/api.ts';
	import ApplicationForm from '#lib/volunteers/ApplicationForm.svelte';
	import { volunteerErrors } from '#lib/volunteers/errors.ts';
	import { placeOf } from '#lib/volunteers/staffing.ts';
	import type { Post, Team } from '#lib/volunteers/types.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/volunteers`);
	const query = createQuery(async () => {
		const id = workspace.id;
		const [teams, posts] = await Promise.all([fetchTeams(id), fetchPosts(id)]);
		return { teams, posts };
	});
	let busy = $state(false);

	const groupsOf = ({ teams, posts }: { teams: Team[]; posts: Post[] }) =>
		[...teams, undefined]
			.map((team) => ({
				team,
				posts: posts
					.filter((post) => (post.teamId ?? undefined) === team?.id)
					.sort((a, b) => a.position - b.position)
			}))
			.filter((group) => group.team || group.posts.length > 0);

	async function move(post: Post, position: number) {
		busy = true;
		try {
			await api(moveVolunteerPost(post.id, { position, version: post.version }));
			await query.reload();
			notifySuccess($_('volunteers.posts.moved', { values: { name: post.name } }));
		} catch (error) {
			volunteerErrors.notify(error);
		} finally {
			busy = false;
		}
	}
</script>

<VolunteersPage title={$_('volunteers.teams.title')}>
	{#snippet actions()}
		{#if !workspace.readonly}
			<ActionButton onclick={() => void navigate(`${base}/posts/new`)}>
				{$_('volunteers.posts.new')}
			</ActionButton>
			{#if workspace.manager}
				<ActionButton kind="tertiary" onclick={() => void navigate(`${base}/teams/new`)}>
					{$_('volunteers.teams.new')}
				</ActionButton>
			{/if}
		{/if}
	{/snippet}
	<QueryView {query}>
		{#snippet children(data)}
			{#if workspace.manager && !workspace.readonly}
				<ApplicationForm publicPosts={data.posts.filter((post) => post.public).length} />
			{/if}
			{#if data.teams.length === 0 && data.posts.length === 0}
				<EmptyState
					title={$_('volunteers.teams.emptyTitle')}
					text={$_('volunteers.teams.emptyText')}
				/>
			{/if}
			{#each groupsOf(data) as { team, posts } (team?.id ?? '')}
				<section aria-label={team?.name ?? $_('volunteers.teams.noTeam')} data-testid="team">
					<div class={['head', team && 'team']} style:border-color={team?.color ?? 'transparent'}>
						<div>
							<h2>{team?.name ?? $_('volunteers.teams.noTeam')}</h2>
							{#if team}
								{#if workspace.manager || team.leads.length > 0}
									<p>
										{team.leads.length > 0
											? $_('volunteers.leads.by', {
													values: { names: team.leads.map((lead) => lead.displayName).join(', ') }
												})
											: $_('volunteers.leads.none')}
									</p>
								{/if}
								{#if team.description}<p>{team.description}</p>{/if}
							{/if}
						</div>
						{#if !workspace.readonly}
							<div class="links">
								{#if team && workspace.manager}
									<AppLink to={`${base}/teams/${team.id}`}>
										{$_('volunteers.teams.manage')}
										<span class="bx--visually-hidden">: {team.name}</span>
									</AppLink>
								{/if}
								<AppLink to={`${base}/posts/new${team ? `?team=${team.id}` : ''}`}>
									{$_('volunteers.posts.add')}
									{#if team}<span class="bx--visually-hidden">: {team.name}</span>{/if}
								</AppLink>
							</div>
						{/if}
					</div>
					{#if posts.length === 0}
						<p class="none">{$_('volunteers.posts.none')}</p>
					{:else}
						<ol>
							{#each posts as post, index (post.id)}
								<li data-testid="post">
									<div>
										<AppLink to={`${base}/posts/${post.id}`}>{post.name}</AppLink>
										<p>
											{[
												placeOf(post),
												$_(
													post.public ? 'volunteers.posts.isPublic' : 'volunteers.posts.isInternal'
												),
												$_('volunteers.posts.shifts', { values: { count: post.shiftCount } })
											]
												.filter(Boolean)
												.join(' · ')}
										</p>
									</div>
									{#if posts.length > 1 && !workspace.readonly}
										<div class="order">
											<button
												type="button"
												disabled={busy || index === 0 || !network.online}
												aria-label={$_('volunteers.posts.up', { values: { name: post.name } })}
												onclick={() => void move(post, index - 1)}
											>
												<ArrowUp size={16} aria-hidden="true" />
											</button>
											<button
												type="button"
												disabled={busy || index === posts.length - 1 || !network.online}
												aria-label={$_('volunteers.posts.down', { values: { name: post.name } })}
												onclick={() => void move(post, index + 1)}
											>
												<ArrowDown size={16} aria-hidden="true" />
											</button>
										</div>
									{/if}
								</li>
							{/each}
						</ol>
					{/if}
				</section>
			{/each}
		{/snippet}
	</QueryView>
</VolunteersPage>

<style>
	section {
		max-width: 60rem;
		margin-block: 2rem;
	}
	.head {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 2rem;
		align-items: flex-start;
		justify-content: space-between;
	}
	/* Couleur de l'équipe ; sans équipe, le titre s'aligne sur la liste. */
	.team {
		padding-left: 0.75rem;
		border-left: 0.375rem solid;
	}
	h2 {
		font-size: 1.25rem;
		font-weight: 600;
		overflow-wrap: anywhere;
	}
	p {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.links {
		display: flex;
		flex-wrap: wrap;
		gap: 0 1.5rem;
	}
	.links :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 2rem;
	}
	section :global(a) {
		color: var(--cds-link-primary, #0f62fe);
	}
	.none {
		margin-top: 0.75rem;
	}
	ol {
		margin: 0.75rem 0 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
		list-style: none;
	}
	li {
		display: flex;
		gap: 1rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 0.625rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		overflow-wrap: anywhere;
	}
	li :global(a) {
		font-weight: 600;
	}
	.order {
		display: flex;
		flex: none;
	}
	.order button {
		display: grid;
		place-items: center;
		width: 2.5rem;
		height: 2.5rem;
		border: 0;
		background: none;
		color: var(--cds-icon-primary, #161616);
		cursor: pointer;
	}
	.order button :global(svg) {
		fill: currentColor;
	}
	.order button:hover:not(:disabled) {
		background: var(--cds-layer-hover, #e8e8e8);
	}
	.order button:focus-visible {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.order button:disabled {
		color: var(--cds-icon-disabled, #c6c6c6);
		cursor: not-allowed;
	}
</style>
