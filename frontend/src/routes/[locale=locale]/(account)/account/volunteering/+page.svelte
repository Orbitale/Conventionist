<script lang="ts">
	/** Mon bénévolat (FS BEN-04) : mes candidatures, évènement par évènement ; en rattacher une. */
	import { untrack } from 'svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		attachVolunteeringByLink,
		listMyVolunteering
	} from '#lib/api/generated/endpoints/volunteer/volunteer.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import CardList from '#lib/account/CardList.svelte';
	import { submitting } from '#lib/account/errors.ts';
	import { openEvents } from '#lib/account/events.ts';
	import ItemCard from '#lib/account/ItemCard.svelte';
	import { tokenFromPastedLink } from '#lib/account/link-input.ts';
	import { allPages } from '#lib/account/pages.ts';
	import Section from '#lib/account/Section.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { MyVolunteering } from '#lib/account/types.ts';
	import { shortWhen } from '#lib/account/when.ts';
	import { nextAssignment } from '#lib/account/volunteering.ts';
	import { toneOf } from '#lib/activities/status.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { tokenFromHash } from '#lib/site/link-token.ts';
	import { eventDates } from '#lib/site/format.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const query = createQuery(() =>
		allPages<MyVolunteering>((params) => api(listMyVolunteering(params)))
	);
	const offers = createQuery(() =>
		openEvents(({ volunteerApplicationsOpen }) => volunteerApplicationsOpen)
	);
	const applied = $derived(
		new Set(
			(query.data ?? [])
				.filter(({ status }) => status !== 'declined' && status !== 'withdrawn')
				.map(({ eventId }) => eventId)
		)
	);
	const OFFERS_STEP = 5;
	let shownOffers = $state(OFFERS_STEP);
	const open = $derived((offers.data ?? []).filter(({ id }) => !applied.has(id)));

	// Lien ouvert depuis l'e-mail (`#token=…`) : prérempli, jamais utilisé sans action.
	const arrived = untrack(() => tokenFromHash(location.hash));
	$effect(() => {
		if (location.hash) history.replaceState(history.state, '', location.pathname);
	});

	const form = createForm({
		initial: { link: arrived ? `#token=${arrived}` : '' },
		validate: ({ link }) => ({
			link: tokenFromPastedLink(link) ? undefined : $_('account.volunteering.attachInvalid')
		}),
		submit: ({ link }) =>
			submitting(api(attachVolunteeringByLink({ token: tokenFromPastedLink(link) ?? '' }))),
		onSuccess: async () => {
			notifySuccess($_('account.volunteering.attached'));
			form.reset({ link: '' });
			await query.reload();
		}
	});
</script>

<Page title={$_('account.volunteering.title')} subtitle={$_('account.volunteering.subtitle')}>
	<QueryView
		{query}
		isEmpty={(items) => items.length === 0}
		emptyTitle={$_('account.volunteering.empty')}
		emptyText={$_('account.volunteering.emptyText')}
	>
		{#snippet children(items)}
			<CardList {items} key={({ id }) => id} testid="volunteerings">
				{#snippet children(item)}
					{const next = $derived(nextAssignment(item, new Date()))}
					<ItemCard
						title={item.eventName}
						headingLevel={2}
						to={`/account/volunteering/${item.id}`}
						testid="volunteering"
						id={item.id}
					>
						{#snippet tags()}
							<StatusTag
								tone={toneOf(item.status)}
								label={$_(`account.volunteering.status.${item.status}`)}
							/>
							{#if !item.eventAvailable}
								<StatusTag tone="neutral" label={$_('account.eventUnavailable')} />
							{/if}
						{/snippet}
						{#if next}
							<p>
								<strong>{$_('account.volunteering.next')}</strong>
								{next.postName}, {shortWhen(next, $locale ?? 'fr')}
							</p>
						{:else}
							<p>{$_(`account.volunteering.explain.${item.status}`)}</p>
						{/if}
						{#if item.decisionMessage}
							<p>
								<strong>{$_('account.volunteering.decision')}</strong>
								{item.decisionMessage}
							</p>
						{/if}
					</ItemCard>
				{/snippet}
			</CardList>
		{/snippet}
	</QueryView>

	<div class="more">
		{#if open.length > 0}
			<Section title={$_('account.volunteering.offers')} testid="volunteer-offers">
				<CardList items={open.slice(0, shownOffers)} key={({ id }) => id}>
					{#snippet children(event)}
						<ItemCard title={event.name} to={`/e/${event.slug}/volunteer`}>
							<p>{eventDates(event, event.timezone, $locale ?? 'fr')}</p>
						</ItemCard>
					{/snippet}
				</CardList>
				{#if open.length > shownOffers}
					<div class="more-offers">
						<ActionButton
							kind="tertiary"
							write={false}
							onclick={() => (shownOffers += OFFERS_STEP)}
							testid="more-offers"
						>
							{$_('account.volunteering.moreOffers')}
						</ActionButton>
					</div>
				{/if}
			</Section>
		{/if}

		<Section
			title={$_('account.volunteering.attachTitle')}
			intro={$_('account.volunteering.attachText', {
				values: { email: session.account?.email ?? '' }
			})}
			testid="attach-volunteering"
		>
			<Form
				{form}
				label={$_('account.volunteering.attachTitle')}
				submitLabel={$_('account.volunteering.attach')}
				guard={false}
			>
				<TextField
					{form}
					name="link"
					label={$_('account.volunteering.attachLink')}
					help={$_('account.volunteering.attachHelp')}
					autocomplete="off"
					required
				/>
			</Form>
		</Section>
	</div>
</Page>

<style>
	.more-offers {
		margin-top: 0.75rem;
	}
	.more {
		margin-top: 2.5rem;
	}
</style>
