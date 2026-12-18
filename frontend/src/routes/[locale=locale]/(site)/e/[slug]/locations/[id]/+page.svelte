<script lang="ts">
	/** Programme d'un emplacement sur toute la durée de l'évènement (FS PUB-05, PLAN-12). */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import {
		listPublicEventLocations,
		listPublicLocationSessions
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { createClock } from '#lib/site/clock.svelte.ts';
	import { getEventContext } from '#lib/site/event-context.ts';
	import { dayLabel } from '#lib/site/format.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import { groupByDay, withDescendants } from '#lib/site/schedule.ts';
	import ScheduleUnpublished from '#lib/site/ScheduleUnpublished.svelte';
	import SessionList from '#lib/site/SessionList.svelte';
	import TimezoneNotice from '#lib/site/TimezoneNotice.svelte';
	import type { PublicLocation, PublicSession } from '#lib/site/types.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const context = getEventContext();
	const event = $derived(context.event);
	const clock = createClock();
	const id = $derived(page.params.id ?? '');

	const query = createQuery(async () => {
		if (!event.schedulePublished) return undefined;
		const [sessions, locations] = await Promise.all([
			api(listPublicLocationSessions(event.slug, id)),
			api(listPublicEventLocations(event.slug))
		]);
		return {
			sessions: collection<PublicSession>(sessions).member,
			locations: collection<PublicLocation>(locations).member
		};
	});

	const location = $derived(query.data?.locations.find((candidate) => candidate.id === id));
	const own = $derived(withDescendants(query.data?.locations ?? [], id));
	/** Une séance qui a lieu dans toute la salle concerne aussi ses stands : on le dit. */
	const noteFor = (session: PublicSession) =>
		own.has(session.locationId)
			? undefined
			: $_('site.location.wholePlace', { values: { place: session.locationFullName } });
</script>

<Page
	title={location?.name ?? $_('site.location.title')}
	subtitle={location ? `${location.fullName} — ${event.name}` : event.name}
	breadcrumb={[
		{ label: $_('site.home.title'), to: '/' },
		{ label: event.name, to: `/e/${event.slug}` },
		{ label: $_('site.nav.maps'), to: `/e/${event.slug}/maps` },
		{ label: location?.name ?? $_('site.location.title') }
	]}
>
	{#if !event.schedulePublished}
		<ScheduleUnpublished {event} />
	{:else}
		<TimezoneNotice timeZone={event.timezone} at={event.startsAt} />
		{#if location?.accessibilityNotes}
			<p class="access">
				<strong>{$_('site.event.accessibility')} :</strong>
				{location.accessibilityNotes}
			</p>
		{/if}
		<QueryView {query}>
			{#snippet children(data)}
				{#if data}
					<div data-testid="location-schedule">
						{#each groupByDay(data.sessions, event.timezone) as day (day.key)}
							<h2>{dayLabel(day.key, $locale ?? 'fr')}</h2>
							<SessionList
								sessions={day.sessions}
								timeZone={event.timezone}
								now={clock.now}
								{noteFor}
							/>
						{:else}
							<EmptyState title={$_('site.location.empty')} />
						{/each}
					</div>
				{/if}
			{/snippet}
		</QueryView>
		<div class="actions">
			<LinkButton to={`/e/${event.slug}/schedule`} kind="tertiary">
				{$_('site.location.all')}
			</LinkButton>
		</div>
	{/if}
</Page>

<style>
	h2 {
		margin: 1.5rem 0 0.5rem;
		font-size: 1.375rem;
		font-weight: 600;
	}
	.access {
		margin-bottom: 1rem;
	}
	.actions {
		margin-top: 2rem;
	}
</style>
