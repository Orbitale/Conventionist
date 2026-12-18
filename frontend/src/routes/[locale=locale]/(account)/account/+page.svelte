<script lang="ts">
	/**
	 * Accueil de « Mon espace » (FS CPT-07) : d'abord ce qui attend une réponse de la personne, puis
	 * son programme (inscriptions, séances animées, créneaux bénévoles) avec les conflits d'horaire,
	 * puis ce qui attend l'organisation. Seules les rubriques utiles à CETTE personne apparaissent.
	 */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listMyInvitations } from '#lib/api/generated/endpoints/my-invitation/my-invitation.ts';
	import { listMyProposals } from '#lib/api/generated/endpoints/proposal/proposal.ts';
	import { listMySchedule } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { listMyVolunteering } from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { buildAgenda, conflictCount } from '#lib/account/agenda.ts';
	import AgendaItem from '#lib/account/AgendaItem.svelte';
	import CardList from '#lib/account/CardList.svelte';
	import InvitationList from '#lib/account/InvitationList.svelte';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import Notice from '#lib/account/Notice.svelte';
	import { allPages } from '#lib/account/pages.ts';
	import Section from '#lib/account/Section.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type {
		MyInvitation,
		MyProposal,
		MyVolunteering,
		ScheduleItem
	} from '#lib/account/types.ts';
	import { toneOf } from '#lib/activities/status.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { createClock } from '#lib/site/clock.svelte.ts';
	import { dayLabel } from '#lib/site/format.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const clock = createClock();
	const query = createQuery(async () => {
		const [schedule, invitations, proposals, volunteering] = await Promise.all([
			allPages<ScheduleItem>((params) => api(listMySchedule(params))),
			api(listMyInvitations()).then((data) => collection<MyInvitation>(data).member),
			allPages<MyProposal>((params) => api(listMyProposals(params))),
			allPages<MyVolunteering>((params) => api(listMyVolunteering(params)))
		]);
		return { schedule, invitations, proposals, volunteering };
	});

	const days = $derived(buildAgenda(query.data?.schedule ?? [], clock.now));
	const conflicts = $derived(conflictCount(days));
	const waiting = $derived(
		(query.data?.proposals ?? []).filter(
			({ status, eventAvailable }) =>
				eventAvailable && (status === 'submitted' || status === 'shortlisted')
		)
	);
	const applications = $derived(
		(query.data?.volunteering ?? []).filter(
			({ status, eventAvailable }) => eventAvailable && status === 'pending'
		)
	);
	/** Candidature d'une affectation du programme (le programme ne porte que l'affectation). */
	const volunteeringOf = $derived(
		new Map(
			(query.data?.volunteering ?? []).flatMap(({ id, assignments }) =>
				assignments.map((assignment) => [assignment.id, id] as const)
			)
		)
	);

	function target(item: ScheduleItem): string {
		if (item.kind === 'registration') return `/account/registrations/${item.id}`;
		if (item.kind === 'hosting') return `/account/sessions/${item.id}`;
		const volunteeringId = volunteeringOf.get(item.id);
		return volunteeringId ? `/account/volunteering/${volunteeringId}` : '/account/volunteering';
	}
</script>

<Page title={$_('account.home.title', { values: { name: session.account?.displayName ?? '' } })}>
	{#if session.account?.totpSetupRequired}
		<Notice title={$_('account.home.totpTitle')} tone="warning" testid="totp-required">
			<p>{$_('account.home.totpText')}</p>
			<LinkButton to="/account/settings" kind="tertiary">
				{$_('account.home.totpAction')}
			</LinkButton>
		</Notice>
	{/if}
	<QueryView {query}>
		{#snippet children({ invitations })}
			{#if invitations.length > 0}
				<Section title={$_('account.home.toAnswer')} testid="home-invitations">
					<InvitationList {invitations} onchanged={() => query.reload()} />
				</Section>
			{/if}

			{#if conflicts > 0}
				<div role="status">
					<Notice
						title={$_('account.home.conflicts', { values: { count: conflicts } })}
						tone="warning"
						testid="conflicts"
					>
						<p>{$_('account.home.conflictsText')}</p>
					</Notice>
				</div>
			{/if}

			{#if days.length > 0}
				<Section title={$_('account.home.agenda')} testid="agenda">
					{#each days as { day, entries } (day)}
						<div class="day">
							<h3>{dayLabel(day, $locale ?? 'fr')}</h3>
							<ol>
								{#each entries as { item, conflicts: overlapping } (`${item.kind}-${item.id}`)}
									<li>
										<AgendaItem {item} to={target(item)} conflicts={overlapping} now={clock.now} />
									</li>
								{/each}
							</ol>
						</div>
					{/each}
				</Section>
			{/if}

			{#if waiting.length + applications.length > 0}
				<Section
					title={$_('account.home.waiting')}
					intro={$_('account.home.waitingText')}
					testid="home-waiting"
				>
					<CardList
						items={[
							...waiting.map((item) => ({
								id: item.id,
								title: item.activityName,
								to: `/account/proposals/${item.id}`,
								event: item.eventName,
								kind: 'proposal' as const,
								status: item.status
							})),
							...applications.map((item) => ({
								id: item.id,
								title: $_('account.home.application'),
								to: `/account/volunteering/${item.id}`,
								event: item.eventName,
								kind: 'volunteering' as const,
								status: item.status
							}))
						]}
						key={({ id }) => id}
					>
						{#snippet children(item)}
							<ItemCard title={item.title} to={item.to} testid="waiting">
								{#snippet tags()}
									<StatusTag
										tone={toneOf(item.status)}
										label={$_(
											item.kind === 'proposal'
												? `activities.proposal.status.${item.status}`
												: `account.volunteering.status.${item.status}`
										)}
									/>
								{/snippet}
								<p class="meta">{item.event}</p>
							</ItemCard>
						{/snippet}
					</CardList>
				</Section>
			{/if}

			{#if days.length === 0}
				<Section
					title={$_('account.home.startTitle')}
					intro={$_('account.home.startText')}
					testid="home-start"
				>
					<div class="start">
						<LinkButton to="/">{$_('account.home.browse')}</LinkButton>
						<LinkButton to="/account/propose" kind="tertiary">
							{$_('activities.propose.action')}
						</LinkButton>
						<LinkButton to="/account/volunteering" kind="tertiary">
							{$_('account.home.volunteer')}
						</LinkButton>
					</div>
				</Section>
			{/if}
		{/snippet}
	</QueryView>

	{#if session.can('manage')}
		<Section title={$_('account.home.manage')} intro={$_('account.home.manageText')}>
			<LinkButton to="/manage" kind="tertiary" testid="to-manage">
				{$_('nav.manage.open')}
			</LinkButton>
		</Section>
	{/if}

	<p class="cache" data-testid="account-cache-mode">
		{session.personalDevice ? $_('session.cache.enabled') : $_('session.cache.disabled')}
	</p>
</Page>

<style>
	.day {
		margin-bottom: 1.5rem;
	}
	h3 {
		margin-bottom: 0.5rem;
		font-size: 1rem;
		font-weight: 600;
	}
	ol {
		display: grid;
		gap: 0.5rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.start {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
	}
	.cache {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
</style>
