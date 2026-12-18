<script lang="ts">
	/** Une inscription : la consulter, changer l'effectif, l'annuler (FS INS-06, INS-07). */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api, NotFoundError } from '#lib/api/errors.ts';
	import {
		cancelMyRegistration,
		getMyRegistration,
		updateMyRegistration
	} from '#lib/api/generated/endpoints/registration/registration.ts';
	import { getPublicSession } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { notifyAccountError, submitting } from '#lib/account/errors.ts';
	import Facts from '#lib/account/Facts.svelte';
	import Notice from '#lib/account/Notice.svelte';
	import Section from '#lib/account/Section.svelte';
	import StatusTag from '#lib/account/StatusTag.svelte';
	import type { MyRegistration } from '#lib/account/types.ts';
	import { when } from '#lib/account/when.ts';
	import { toneOf } from '#lib/activities/status.ts';
	import RegistrationEdit from '#lib/site/RegistrationEdit.svelte';
	import TimezoneNotice from '#lib/site/TimezoneNotice.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const id = $derived(page.params.id ?? '');
	const query = createQuery(async () => {
		const registration = await api(getMyRegistration(id));
		if (!registration.eventAvailable) return { registration, session: undefined };
		try {
			// Places restantes : la fiche publique de la séance les donne, si elle est lisible.
			return { registration, session: await api(getPublicSession(registration.sessionId)) };
		} catch (error) {
			if (error instanceof NotFoundError) return { registration, session: undefined };
			throw error;
		}
	});

	let cancelling = $state(false);
	async function cancel(registration: MyRegistration) {
		const accepted = await confirm({
			title: $_('account.registrations.cancelTitle'),
			message: $_('account.registrations.cancelText', {
				values: { title: registration.sessionTitle, when: when(registration, $locale ?? 'fr') }
			}),
			confirmLabel: $_('account.registrations.cancel'),
			danger: true
		});
		if (!accepted) return;
		cancelling = true;
		try {
			await api(cancelMyRegistration(registration.id, { version: registration.version }));
			notifySuccess($_('account.registrations.cancelled'));
		} catch (error) {
			notifyAccountError(error);
		} finally {
			cancelling = false;
			await query.reload();
		}
	}
</script>

<Page
	title={query.data?.registration.sessionTitle ?? $_('account.registrations.one')}
	subtitle={query.data?.registration.eventName}
	breadcrumb={[
		{ label: $_('account.nav.registrations'), to: '/account/registrations' },
		{ label: query.data?.registration.sessionTitle ?? '…' }
	]}
>
	<QueryView {query}>
		{#snippet children({ registration, session })}
			<p class="state" data-testid="registration-state" data-status={registration.status}>
				<StatusTag
					tone={toneOf(registration.status === 'cancelled' ? 'withdrawn' : registration.status)}
					label={$_(`account.registrations.status.${registration.status}`)}
				/>
			</p>
			{#if registration.cancellationReason}
				<Notice title={$_('account.registrations.reason')} tone="error">
					<p>{registration.cancellationReason}</p>
				</Notice>
			{/if}
			{#if !registration.eventAvailable}
				<Notice title={$_('account.eventUnavailable')} tone="warning">
					<p>{$_('account.eventUnavailableText')}</p>
				</Notice>
			{/if}
			{#if registration.attendeeMessage}
				<Notice title={$_('account.registrations.message')} testid="attendee-message">
					<p class="text">{registration.attendeeMessage}</p>
				</Notice>
			{/if}
			<Facts
				items={[
					{
						label: $_('activities.session.when'),
						value: when(registration, $locale ?? 'fr')
					},
					{ label: $_('activities.session.where'), value: registration.locationFullName },
					{
						label: $_('account.registrations.for'),
						value: $_('account.registrations.party', {
							values: { name: registration.name, count: registration.partySize }
						}),
						testid: 'registration-party'
					},
					{
						label: $_('public.party.companions'),
						value: registration.companions.join(', ')
					}
				]}
			/>
			<TimezoneNotice timeZone={registration.timezone} at={registration.startsAt} />
			{#if session}
				<p class="link">
					<AppLink to={`/e/${session.eventSlug}/sessions/${session.id}`} class="bx--link">
						{$_('activities.session.publicPage')}
					</AppLink>
				</p>
			{:else if registration.eventAvailable}
				<p class="link">
					<AppLink to={`/e/${registration.eventSlug}`} class="bx--link">
						{$_('account.seeEvent', { values: { name: registration.eventName } })}
					</AppLink>
				</p>
			{/if}

			{#if registration.editable}
				<Section title={$_('account.registrations.edit')}>
					{#key registration.version}
						<RegistrationEdit
							{registration}
							seatsLeft={session?.seatsLeft}
							save={async (input) => {
								const { id, version } = registration;
								await submitting(api(updateMyRegistration(id, { ...input, version })));
								notifySuccess($_('account.registrations.saved'));
								await query.reload();
							}}
							onreload={() => query.reload()}
						/>
					{/key}
				</Section>
				<Section
					title={$_('account.registrations.cancelSection')}
					intro={$_('account.registrations.cancelIntro')}
				>
					<ActionButton
						kind="danger-tertiary"
						loading={cancelling}
						onclick={() => void cancel(registration)}
						testid="cancel-registration"
					>
						{$_('account.registrations.cancel')}
					</ActionButton>
				</Section>
			{:else if registration.status === 'confirmed' && registration.eventAvailable}
				<p>{$_('account.registrations.locked')}</p>
			{/if}
		{/snippet}
	</QueryView>
</Page>

<style>
	.state {
		margin-bottom: 1.5rem;
	}
	.text {
		white-space: pre-line;
	}
	.link {
		margin-bottom: 2rem;
	}
</style>
