<script lang="ts">
	/** « Ma séance » (FS PROP-09 à PROP-11, PROP-13) : tout ce qu'il faut le jour J, sur un téléphone. */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import {
		closeSessionRegistrations,
		getSessionForHost,
		openSessionRegistrations
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { notifyAccountError } from '#lib/account/errors.ts';
	import Facts from '#lib/account/Facts.svelte';
	import { publicEventBySlug } from '#lib/account/events.ts';
	import Notice from '#lib/account/Notice.svelte';
	import Section from '#lib/account/Section.svelte';
	import type { HostedSession } from '#lib/account/types.ts';
	import { hasStarted, isPast, when } from '#lib/account/when.ts';
	import AttendeesPanel from '#lib/activities/AttendeesPanel.svelte';
	import CancellationPanel from '#lib/activities/CancellationPanel.svelte';
	import { registrationSummary } from '#lib/activities/session-text.ts';
	import SessionVolunteersPanel from '#lib/activities/SessionVolunteersPanel.svelte';
	import { createClock } from '#lib/site/clock.svelte.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import { loadPlaces } from '#lib/site/place.ts';
	import PlaceLink from '#lib/site/PlaceLink.svelte';
	import TimezoneNotice from '#lib/site/TimezoneNotice.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const id = $derived(page.params.id ?? '');
	const query = createQuery(() => api(getSessionForHost(id)));
	const clock = createClock();
	const slug = $derived(query.data?.eventAvailable ? query.data.eventSlug : undefined);
	const places = createQuery(async () => {
		const event = slug ? await publicEventBySlug(slug) : undefined;
		return event ? await loadPlaces(event) : undefined;
	});
	let switching = $state(false);

	const active = (session: HostedSession) =>
		session.status === 'planned' && session.eventAvailable && !isPast(session, clock.now);

	async function toggle(session: HostedSession) {
		const change = session.registrationsOpen ? closeSessionRegistrations : openSessionRegistrations;
		switching = true;
		try {
			await api(change(session.id, { version: session.version }));
			notifySuccess(
				$_(
					session.registrationsOpen
						? 'activities.session.closedDone'
						: 'activities.session.openedDone'
				)
			);
		} catch (error) {
			notifyAccountError(error);
		} finally {
			switching = false;
			await query.reload();
		}
	}
</script>

<Page
	title={query.data?.title ?? $_('activities.session.title')}
	subtitle={query.data?.eventName}
	breadcrumb={[
		{ label: $_('account.nav.activities'), to: '/account/activities' },
		{ label: query.data?.title ?? $_('activities.session.title') }
	]}
>
	<QueryView {query}>
		{#snippet children(session)}
			{#if session.status === 'cancelled'}
				<Notice
					title={$_('activities.session.cancelledTitle')}
					tone="error"
					testid="session-cancelled"
				>
					{#if session.cancellationReason}<p>{session.cancellationReason}</p>{/if}
				</Notice>
			{:else if !session.eventAvailable}
				<Notice title={$_('account.eventUnavailable')} tone="warning">
					<p>{$_('account.eventUnavailableText')}</p>
				</Notice>
			{/if}

			<div class="screen">
				<Facts
					items={[
						{ label: $_('activities.session.when'), value: when(session, $locale ?? 'fr') },
						{ label: $_('activities.session.where'), value: session.locationFullName },
						{
							label: $_('activities.session.available'),
							value: session.slotEquipment || $_('activities.session.nothingListed')
						},
						{ label: $_('activities.session.required'), value: session.requiredEquipment }
					]}
				/>
				<TimezoneNotice timeZone={session.timezone} at={session.startsAt} />
				{#if session.eventAvailable}
					<p class="links">
						<AppLink to={`/e/${session.eventSlug}/sessions/${session.id}`} class="bx--link">
							{$_('activities.session.publicPage')}
						</AppLink>
						<PlaceLink
							slug={session.eventSlug}
							places={places.data}
							locationId={session.locationId}
							name={session.locationFullName}
						/>
					</p>
				{/if}
			</div>

			{#if session.access === 'registration'}
				<div class="screen">
					<Section title={$_('activities.session.registrations')} testid="registrations-state">
						<p class="summary" data-testid="registration-summary">
							{registrationSummary(session, $_)}
						</p>
						{#if active(session) && session.canManageAttendees && !hasStarted(session, clock.now)}
							<ActionButton
								kind="tertiary"
								loading={switching}
								onclick={() => void toggle(session)}
								testid="toggle-registrations"
							>
								{$_(
									session.registrationsOpen
										? 'activities.session.closeAction'
										: 'activities.session.openAction'
								)}
							</ActionButton>
						{:else if !session.canManageAttendees}
							<p>{$_('activities.session.readOnly')}</p>
						{/if}
					</Section>
				</div>
				<AttendeesPanel {session} editable={active(session)} onchanged={() => query.reload()} />
			{:else}
				<Section title={$_('activities.session.registrations')}>
					<p>{$_('activities.session.freeText')}</p>
				</Section>
			{/if}

			<div class="screen">
				<SessionVolunteersPanel {session} editable={active(session)} />
				<CancellationPanel
					{session}
					editable={active(session) && !hasStarted(session, clock.now)}
				/>
				<LinkButton to="/account/activities" kind="tertiary">
					{$_('activities.session.back')}
				</LinkButton>
			</div>
		{/snippet}
	</QueryView>
</Page>

<style>
	.links {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1.5rem;
		margin-bottom: 2rem;
	}
	.links :global(a) {
		display: inline-block;
		min-height: 1.5rem;
	}
	.summary {
		margin-bottom: 0.75rem;
		font-size: 1.125rem;
	}
	@media print {
		.screen {
			display: none;
		}
	}
</style>
