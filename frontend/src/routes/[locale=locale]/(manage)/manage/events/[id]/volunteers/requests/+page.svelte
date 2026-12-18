<script lang="ts">
	/** Aide demandée par les personnes qui animent une séance (FS BENO-11). */
	import { TextArea } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import {
		declineVolunteerRequest,
		listVolunteerRequests
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { fetchAll } from '#lib/events/api.ts';
	import { setParams } from '#lib/events/navigate.ts';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { fetchPosts, fetchTeams } from '#lib/volunteers/api.ts';
	import { whenText } from '#lib/volunteers/format.ts';
	import FormModal from '#lib/volunteers/FormModal.svelte';
	import FulfilModal from '#lib/volunteers/FulfilModal.svelte';
	import Segmented from '#lib/volunteers/Segmented.svelte';
	import type { HostRequest } from '#lib/volunteers/types.ts';
	import VolunteersPage from '#lib/volunteers/VolunteersPage.svelte';

	const STATUSES = ['open', 'accepted', 'declined'] as const;
	const workspace = useEvent();
	const base = $derived(`/manage/events/${workspace.id}/volunteers`);
	const zone = $derived(workspace.summary.timezone);
	const status = $derived(
		STATUSES.find((name) => name === page.url.searchParams.get('status')) ?? 'open'
	);
	const query = createQuery(async () => {
		const [id, wanted] = [workspace.id, status];
		if (!workspace.manager) return { requests: [], posts: [], teams: [] };
		const [requests, posts, teams] = await Promise.all([
			fetchAll<HostRequest>((paging) =>
				api(listVolunteerRequests(id, { ...paging, status: wanted }))
			),
			fetchPosts(id),
			fetchTeams(id)
		]);
		return { requests, posts, teams };
	});

	let fulfilling = $state.raw<HostRequest>();
	let declining = $state.raw<HostRequest>();
	let message = $state('');
</script>

<VolunteersPage title={$_('volunteers.requests.title')} managerOnly>
	<p class="intro">{$_('volunteers.requests.intro')}</p>
	<div class="filter">
		<Segmented
			label={$_('volunteers.people.status')}
			options={STATUSES.map((name) => ({
				value: name,
				label: $_(`volunteers.status.request.${name}`)
			}))}
			value={status}
			onchange={(next) => void setParams({ status: next === 'open' ? undefined : next })}
		/>
	</div>
	<QueryView
		{query}
		isEmpty={(data) => data.requests.length === 0}
		emptyTitle={$_('volunteers.requests.empty')}
	>
		{#snippet children(data)}
			<ReadOnly>
				<ul data-testid="requests">
					{#each data.requests as request (request.id)}
						<li data-testid="request">
							<div>
								<strong>{request.sessionTitle}</strong>
								<p>
									{whenText(request, zone, $locale ?? DEFAULT_LOCALE)} ·
									{$_('volunteers.requests.count', { values: { count: request.count } })}
								</p>
								<p class="meta">
									{$_('volunteers.requests.by', { values: { name: request.requestedByName } })}
								</p>
								{#if request.instructions}<p>« {request.instructions} »</p>{/if}
							</div>
							{#if request.status === 'open'}
								<div class="actions">
									<ActionButton
										size="small"
										disabled={data.posts.length === 0}
										onclick={() => (fulfilling = request)}
										testid="request-fulfil"
									>
										{$_('volunteers.requests.fulfil')}
										<span class="bx--visually-hidden">: {request.sessionTitle}</span>
									</ActionButton>
									<ActionButton
										kind="ghost"
										size="small"
										onclick={() => {
											message = '';
											declining = request;
										}}
										testid="request-decline"
									>
										{$_('volunteers.wishes.decline')}
										<span class="bx--visually-hidden">: {request.sessionTitle}</span>
									</ActionButton>
								</div>
							{:else if request.shiftId}
								<AppLink to={`${base}/shifts/${request.shiftId}`}>
									{$_('volunteers.requests.seeShift')}
									<span class="bx--visually-hidden">: {request.sessionTitle}</span>
								</AppLink>
							{/if}
						</li>
					{/each}
				</ul>
				{#if data.posts.length === 0}<p>{$_('volunteers.requests.needPost')}</p>{/if}
			</ReadOnly>
		{/snippet}
	</QueryView>
</VolunteersPage>

{#if fulfilling && query.data}
	<FulfilModal
		request={fulfilling}
		posts={query.data.posts}
		teams={query.data.teams}
		onclose={() => (fulfilling = undefined)}
		ondone={() => query.reload()}
	/>
{:else if declining}
	{const target = $derived(declining)}
	<FormModal
		heading={$_('volunteers.requests.declineTitle', { values: { title: target.sessionTitle } })}
		submitLabel={$_('volunteers.wishes.decline')}
		danger
		submit={async () => {
			await api(declineVolunteerRequest(target.id, { message: message.trim() || null }));
			notifySuccess($_('volunteers.requests.declined'));
			await query.reload();
		}}
		onclose={() => (declining = undefined)}
		focus="textarea"
	>
		<TextArea
			labelText={$_('volunteers.people.message')}
			helperText={$_('volunteers.requests.messageHelp')}
			maxlength={LIMITS.text}
			bind:value={message}
		/>
	</FormModal>
{/if}

<style>
	.intro {
		max-width: 44rem;
		margin-bottom: 1rem;
		color: var(--cds-text-secondary, #525252);
	}
	ul {
		max-width: 60rem;
		margin: 1rem 0;
		padding: 0;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 1.5rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 1rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		overflow-wrap: anywhere;
	}
	li :global(a) {
		color: var(--cds-link-primary, #0f62fe);
	}
	.meta {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
	}
	.filter {
		margin-bottom: 1rem;
	}
</style>
