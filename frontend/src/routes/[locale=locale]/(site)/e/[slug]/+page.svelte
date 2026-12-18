<script lang="ts">
	/** Page d'un évènement (FS PUB-02) : présentation, infos pratiques, plans, extrait du programme. */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { listPublicEventSessions } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { listPublicEventMaps } from '#lib/api/generated/endpoints/venue/venue.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { createClock } from '#lib/site/clock.svelte.ts';
	import { getEventContext } from '#lib/site/event-context.ts';
	import EventMaps from '#lib/site/EventMaps.svelte';
	import EventOverview from '#lib/site/EventOverview.svelte';
	import { dayLabel, eventDates } from '#lib/site/format.ts';
	import { defaultDay, excerptOf } from '#lib/site/schedule.ts';
	import SessionItem from '#lib/site/SessionItem.svelte';
	import type { PublicMap, PublicSession } from '#lib/site/types.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const EXCERPT = 6;

	const context = getEventContext();
	const event = $derived(context.event);
	const base = $derived(`/e/${event.slug}`);
	const clock = createClock();
	// L'heure d'ouverture de la page fixe le jour montré : il ne change pas sous les yeux.
	const openedAt = clock.now;
	const day = $derived(defaultDay(event.days, openedAt, event.timezone));
	const otherDays = $derived(event.days.filter((other) => other !== day));

	const maps = createQuery(async () => {
		const data = await api(listPublicEventMaps(event.slug));
		return collection<Pick<PublicMap, 'id' | 'name'>>(data).member;
	});
	const sessions = createQuery(async () => {
		if (!event.schedulePublished || !day) return [];
		const data = await api(listPublicEventSessions(event.slug, { day }));
		return collection<PublicSession>(data).member;
	});
</script>

{#snippet plans()}
	<EventMaps {event} maps={maps.data ?? []} path={base} headingLevel={3} />
{/snippet}

{#snippet excerpt()}
	{#if day}
		<h3>{dayLabel(day, $locale ?? 'fr')}</h3>
		<QueryView
			query={sessions}
			isEmpty={(list) => list.length === 0}
			emptyTitle={$_('site.schedule.emptyDay')}
		>
			{#snippet children(list)}
				{const shown = $derived(excerptOf(list, openedAt, EXCERPT))}
				<ul data-testid="event-excerpt">
					{#each shown as session (session.id)}
						<SessionItem {session} timeZone={event.timezone} now={clock.now} />
					{/each}
				</ul>
				{#if list.length > shown.length}
					<p class="more">
						<AppLink to={`${base}/schedule?day=${day}`} class="bx--link" data-testid="event-day">
							{$_('site.schedule.excerpt', { values: { count: list.length } })}
						</AppLink>
					</p>
				{/if}
			{/snippet}
		</QueryView>
		{#if otherDays.length > 0}
			<nav class="days" aria-label={$_('site.schedule.otherDays')}>
				<ul>
					{#each otherDays as other (other)}
						<li>
							<AppLink to={`${base}/schedule?day=${other}`} class="bx--link">
								{dayLabel(other, $locale ?? 'fr')}
							</AppLink>
						</li>
					{/each}
				</ul>
			</nav>
		{/if}
	{/if}
{/snippet}

<Page
	title={event.name}
	subtitle={eventDates(event, event.timezone, $locale ?? 'fr')}
	breadcrumb={[{ label: $_('site.home.title'), to: '/' }, { label: event.name }]}
>
	<EventOverview
		{event}
		maps={maps.data && maps.data.length > 0 ? plans : undefined}
		schedule={excerpt}
	/>
</Page>

<style>
	h3 {
		margin: 0 0 0.75rem;
		font-size: 1.125rem;
		font-weight: 600;
	}
	.more {
		margin-top: 1rem;
	}
	.days ul {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1.5rem;
		margin-top: 1rem;
	}
	.days :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 2.75rem;
	}
</style>
