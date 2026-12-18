<script lang="ts">
	/**
	 * Mon bénévolat pour un évènement (FS BEN-04 à BEN-09) : réponse de l'organisation, missions
	 * confirmées, créneaux en libre-service, souhaits, disponibilités, retrait.
	 */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import type { ShiftWishInput } from '#lib/api/generated/model/shiftWishInput.ts';
	import {
		addMyShiftWish,
		getMyVolunteering,
		listPublicVolunteerPosts,
		listSelfServiceShifts,
		resignMyShiftAssignment,
		selfAssignToShift,
		updateMyVolunteering,
		withdrawMyShiftWish,
		withdrawMyVolunteering
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import CardList from '#lib/account/CardList.svelte';
	import { notifyAccountError, submitting } from '#lib/account/errors.ts';
	import { publicEventBySlug } from '#lib/account/events.ts';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import Notice from '#lib/account/Notice.svelte';
	import { allPages } from '#lib/account/pages.ts';
	import Section from '#lib/account/Section.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { MyVolunteering, SelfServiceShift } from '#lib/account/types.ts';
	import { activeAssignments, isOpen } from '#lib/account/volunteering.ts';
	import { when } from '#lib/account/when.ts';
	import { toneOf } from '#lib/activities/status.ts';
	import { loadPlaces } from '#lib/site/place.ts';
	import PlaceLink from '#lib/site/PlaceLink.svelte';
	import TimezoneNotice from '#lib/site/TimezoneNotice.svelte';
	import type { PublicVolunteerPost } from '#lib/site/types.ts';
	import VolunteeringEdit from '#lib/site/VolunteeringEdit.svelte';
	import WishAdd from '#lib/site/WishAdd.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const id = $derived(page.params.id ?? '');
	const query = createQuery(async () => {
		const current = id;
		const volunteering = await api(getMyVolunteering(current));
		if (!isOpen(volunteering)) return { volunteering, event: undefined, posts: [], shifts: [] };
		const event = await publicEventBySlug(volunteering.eventSlug);
		const [posts, shifts] = await Promise.all([
			event?.volunteerApplicationsOpen
				? api(listPublicVolunteerPosts(event.slug)).then(
						(data) => collection<PublicVolunteerPost>(data).member
					)
				: [],
			volunteering.status === 'accepted'
				? allPages<SelfServiceShift>((params) => api(listSelfServiceShifts(current, params)))
				: []
		]);
		return { volunteering, event, posts, shifts };
	});

	/** Plans de l'évènement, seulement si une mission a un emplacement (BEN-04). */
	const placed = $derived(
		query.data?.volunteering.assignments.some(({ locationId }) => locationId) ?? false
	);
	const places = createQuery(async () => {
		const event = query.data?.event;
		return event && placed ? await loadPlaces(event) : undefined;
	});

	let busy = $state<string>();
	let editing = $state(false);

	async function act(key: string, work: () => Promise<unknown>, done: string): Promise<boolean> {
		busy = key;
		try {
			await work();
			notifySuccess(done);
			return true;
		} catch (error) {
			notifyAccountError(error);
			return false;
		} finally {
			busy = undefined;
			await query.reload();
		}
	}

	async function ask(
		texts: { title: string; message: string; confirmLabel: string },
		key: string,
		work: () => Promise<unknown>,
		done: string
	) {
		if (await confirm({ ...texts, danger: true })) await act(key, work, done);
	}

	const resign = (assignment: MyVolunteering['assignments'][number]) =>
		ask(
			{
				title: $_('account.volunteering.resignTitle'),
				message: $_('account.volunteering.resignText', {
					values: { post: assignment.postName, when: when(assignment, $locale ?? 'fr') }
				}),
				confirmLabel: $_('account.volunteering.resign')
			},
			assignment.id,
			() => api(resignMyShiftAssignment(assignment.id)),
			$_('account.volunteering.resigned')
		);

	const withdrawWish = (wish: MyVolunteering['wishes'][number]) =>
		ask(
			{
				title: $_('account.volunteering.wishWithdrawTitle'),
				message: `${wish.postName}, ${when(wish, $locale ?? 'fr')}`,
				confirmLabel: $_('account.volunteering.wishWithdraw')
			},
			wish.id,
			() => api(withdrawMyShiftWish(wish.id)),
			$_('account.volunteering.wishWithdrawn')
		);

	const withdraw = (volunteering: MyVolunteering) =>
		ask(
			{
				title: $_('account.volunteering.withdrawTitle', {
					values: { event: volunteering.eventName }
				}),
				message: $_('account.volunteering.withdrawText'),
				confirmLabel: $_('account.volunteering.withdraw')
			},
			'withdraw',
			() => api(withdrawMyVolunteering(volunteering.id, { version: volunteering.version })),
			$_('account.volunteering.withdrawn')
		);

	const take = (shift: SelfServiceShift) =>
		act(
			shift.id,
			() => api(selfAssignToShift(id, { shiftId: shift.id })),
			$_('account.volunteering.taken')
		);

	async function addWish(wish: ShiftWishInput): Promise<boolean> {
		try {
			await api(addMyShiftWish(id, wish));
			await query.reload();
			return true;
		} catch (error) {
			notifyAccountError(error);
			return false;
		}
	}

	const duration = (count: number) => $_('account.volunteering.hours', { values: { count } });
</script>

<Page
	title={query.data?.volunteering.eventName ?? $_('account.volunteering.title')}
	breadcrumb={[
		{ label: $_('account.nav.volunteering'), to: '/account/volunteering' },
		{ label: query.data?.volunteering.eventName ?? '…' }
	]}
>
	<QueryView {query}>
		{#snippet children({ volunteering, event, posts, shifts })}
			{const open = $derived(isOpen(volunteering))}
			{const assignments = $derived(activeAssignments(volunteering))}
			<div class="state" data-testid="volunteering-state" data-status={volunteering.status}>
				<StatusTag
					tone={toneOf(volunteering.status)}
					label={$_(`account.volunteering.status.${volunteering.status}`)}
				/>
				<p>{$_(`account.volunteering.explain.${volunteering.status}`)}</p>
			</div>
			{#if volunteering.decisionMessage}
				<Notice title={$_('account.volunteering.decision')} testid="decision-message">
					<p class="text">{volunteering.decisionMessage}</p>
				</Notice>
			{/if}
			{#if !volunteering.eventAvailable}
				<Notice title={$_('account.eventUnavailable')} tone="warning">
					<p>{$_('account.eventUnavailableText')}</p>
				</Notice>
			{/if}
			{#if event}
				<p class="event">
					<AppLink to={`/e/${event.slug}`} class="bx--link">
						{$_('account.seeEvent', { values: { name: event.name } })}
					</AppLink>
				</p>
				<TimezoneNotice timeZone={volunteering.timezone} at={event.startsAt} />
			{/if}

			{#if assignments.length > 0 || volunteering.status === 'accepted'}
				<Section title={$_('account.volunteering.assignments')} testid="assignments">
					{#if assignments.length > 0}
						<p class="hours">
							{$_('account.volunteering.hoursSummary', {
								values: {
									planned: duration(volunteering.plannedHours),
									done: duration(volunteering.doneHours)
								}
							})}
						</p>
						<CardList items={assignments} key={(item) => item.id}>
							{#snippet children(assignment)}
								<ItemCard title={assignment.postName} testid="assignment">
									{#snippet tags()}
										<StatusTag
											tone={toneOf(assignment.status)}
											label={$_(`account.volunteering.assignment.${assignment.status}`)}
										/>
									{/snippet}
									<p>
										<strong>{when(assignment, $locale ?? 'fr')}</strong>
										{#if assignment.locationFullName}
											<br />{assignment.locationFullName}
										{/if}
										{#if event && assignment.locationFullName}
											<br /><PlaceLink
												slug={event.slug}
												places={places.data}
												locationId={assignment.locationId}
												name={assignment.locationFullName}
											/>
										{/if}
									</p>
									{#if assignment.instructions}
										<p class="text" data-testid="instructions">
											<strong>{$_('account.volunteering.instructions')}</strong>
											{assignment.instructions}
										</p>
									{/if}
									{#snippet actions()}
										{#if open && assignment.status === 'assigned'}
											<ActionButton
												kind="ghost"
												size="field"
												loading={busy === assignment.id}
												onclick={() => void resign(assignment)}
												testid="resign"
											>
												{$_('account.volunteering.resign')}<span class="bx--visually-hidden">
													&nbsp;: {assignment.postName}, {when(assignment, $locale ?? 'fr')}
												</span>
											</ActionButton>
										{/if}
									{/snippet}
								</ItemCard>
							{/snippet}
						</CardList>
					{:else}
						<p>{$_('account.volunteering.noAssignment')}</p>
					{/if}
				</Section>
			{/if}

			{#if shifts.length > 0}
				<Section
					title={$_('account.volunteering.selfService')}
					intro={$_('account.volunteering.selfServiceText')}
					testid="self-service"
				>
					<CardList items={shifts} key={(shift) => shift.id}>
						{#snippet children(shift)}
							<ItemCard title={shift.postName} testid="self-service-shift">
								{#snippet tags()}
									{#if shift.assigned}
										<StatusTag tone="success" label={$_('account.volunteering.mine')} />
									{:else if shift.full}
										<StatusTag tone="neutral" label={$_('account.volunteering.full')} />
									{/if}
								{/snippet}
								<p>
									{when(shift, $locale ?? 'fr')}{shift.locationFullName
										? ` · ${shift.locationFullName}`
										: ''}
								</p>
								{#snippet actions()}
									{#if !shift.assigned && !shift.full}
										<ActionButton
											kind="tertiary"
											size="field"
											loading={busy === shift.id}
											onclick={() => void take(shift)}
											testid="take-shift"
										>
											{$_('account.volunteering.take')}<span class="bx--visually-hidden">
												&nbsp;: {shift.postName}, {when(shift, $locale ?? 'fr')}
											</span>
										</ActionButton>
									{/if}
								{/snippet}
							</ItemCard>
						{/snippet}
					</CardList>
				</Section>
			{/if}

			<Section
				title={$_('account.volunteering.wishes')}
				intro={$_('account.volunteering.wishesText')}
				testid="wishes"
			>
				{#if volunteering.anywhere}
					<p class="anywhere">{$_('account.volunteering.anywhere')}</p>
				{/if}
				{#if volunteering.wishes.length > 0}
					<CardList items={volunteering.wishes} key={(wish) => wish.id}>
						{#snippet children(wish)}
							<ItemCard title={wish.postName} testid="wish">
								{#snippet tags()}
									<StatusTag
										tone={toneOf(wish.status)}
										label={$_(`account.volunteering.wish.${wish.status}`)}
									/>
									{#if !wish.shiftId}
										<StatusTag tone="neutral" label={$_('account.volunteering.freeRange')} />
									{/if}
								{/snippet}
								<p>{when(wish, $locale ?? 'fr')}</p>
								{#if wish.comment}<p class="meta">{wish.comment}</p>{/if}
								{#snippet actions()}
									{#if open && wish.status === 'pending'}
										<ActionButton
											kind="ghost"
											size="field"
											loading={busy === wish.id}
											onclick={() => void withdrawWish(wish)}
											testid="withdraw-wish"
										>
											{$_('account.volunteering.wishWithdraw')}<span class="bx--visually-hidden">
												&nbsp;: {wish.postName}, {when(wish, $locale ?? 'fr')}
											</span>
										</ActionButton>
									{/if}
								{/snippet}
							</ItemCard>
						{/snippet}
					</CardList>
				{:else if !volunteering.anywhere}
					<p>{$_('account.volunteering.noWish')}</p>
				{/if}
				{#if open && event && posts.length > 0}
					<h3>{$_('account.volunteering.addWish')}</h3>
					<WishAdd {event} {posts} onadd={addWish} />
				{/if}
			</Section>

			<Section title={$_('account.volunteering.details')} testid="volunteering-details">
				{#if editing && event}
					<VolunteeringEdit
						volunteer={volunteering}
						{event}
						oncancel={() => (editing = false)}
						onreload={() => query.reload()}
						save={async (input) => {
							const { id: target, version } = volunteering;
							await submitting(api(updateMyVolunteering(target, { ...input, version })));
							notifySuccess($_('account.volunteering.saved'));
							editing = false;
							await query.reload();
						}}
					/>
				{:else}
					<dl>
						<dt>{$_('account.volunteering.name')}</dt>
						<dd data-testid="volunteer-name">{volunteering.name}</dd>
						<dt>{$_('account.volunteering.phone')}</dt>
						<dd>{volunteering.ownPhone || $_('account.volunteering.unset')}</dd>
						<dt>{$_('account.volunteering.skills')}</dt>
						<dd>{volunteering.skills || $_('account.volunteering.unset')}</dd>
						<dt>{$_('account.volunteering.availabilities')}</dt>
						<dd data-testid="availabilities">
							{#if volunteering.availabilities.length > 0}
								<ul>
									{#each volunteering.availabilities as range (range.startsAt)}
										<li>{when(range, $locale ?? 'fr')}</li>
									{/each}
								</ul>
							{:else}
								{$_('account.volunteering.unset')}
							{/if}
							{#if volunteering.availabilityComment}
								<p>{volunteering.availabilityComment}</p>
							{/if}
						</dd>
					</dl>
					{#if open && event}
						<ActionButton
							kind="tertiary"
							write={false}
							onclick={() => (editing = true)}
							testid="edit-volunteering"
						>
							{$_('account.volunteering.edit')}
						</ActionButton>
					{/if}
				{/if}
			</Section>

			{#if open}
				<Section
					title={$_('account.volunteering.withdrawSection')}
					intro={$_('account.volunteering.withdrawText')}
				>
					<ActionButton
						kind="danger-tertiary"
						loading={busy === 'withdraw'}
						onclick={() => void withdraw(volunteering)}
						testid="withdraw-volunteering"
					>
						{$_('account.volunteering.withdraw')}
					</ActionButton>
				</Section>
			{:else if volunteering.eventAvailable && (volunteering.status === 'declined' || volunteering.status === 'withdrawn')}
				<p>
					<AppLink to={`/e/${volunteering.eventSlug}/volunteer`} class="bx--link">
						{$_('account.volunteering.applyAgain')}
					</AppLink>
				</p>
			{/if}
		{/snippet}
	</QueryView>
</Page>

<style>
	.state {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		max-width: 52rem;
		margin-bottom: 1.5rem;
	}
	.text {
		white-space: pre-line;
	}
	.event,
	.hours,
	.anywhere {
		margin-bottom: 0.75rem;
	}
	h3 {
		margin: 1.5rem 0 0.75rem;
		font-size: 1rem;
		font-weight: 600;
	}
	dl {
		margin-bottom: 1rem;
	}
	dt {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	dd {
		margin: 0 0 0.75rem;
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
</style>
