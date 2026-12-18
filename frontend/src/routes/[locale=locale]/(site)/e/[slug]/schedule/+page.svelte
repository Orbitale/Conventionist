<script lang="ts">
	/**
	 * Programme jour par jour (FS PUB-03, PUB-04, PUB-07). La journée entière est lue une fois ; les
	 * filtres s'appliquent dans le navigateur et vivent dans l'URL.
	 */
	import { Checkbox, Search, Select, SelectItem } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import {
		listPublicEventLocations,
		listPublicEventSessions
	} from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { createClock } from '#lib/site/clock.svelte.ts';
	import DayTabs from '#lib/site/DayTabs.svelte';
	import { getEventContext } from '#lib/site/event-context.ts';
	import { dayLabel } from '#lib/site/format.ts';
	import {
		ACTIVITY_TYPES,
		audiencesOf,
		countFilters,
		dayOf,
		defaultDay,
		filterSessions,
		NO_FILTERS,
		nowAndNext,
		readFilters,
		writeFilters,
		type ScheduleFilters
	} from '#lib/site/schedule.ts';
	import ScheduleUnpublished from '#lib/site/ScheduleUnpublished.svelte';
	import SessionItem from '#lib/site/SessionItem.svelte';
	import SessionList from '#lib/site/SessionList.svelte';
	import TimezoneNotice from '#lib/site/TimezoneNotice.svelte';
	import type { PublicLocation, PublicSession } from '#lib/site/types.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { collection } from '#lib/ui/list/hydra.ts';
	import Page from '#lib/ui/Page.svelte';
	import EmptyState from '#lib/ui/states/EmptyState.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const context = getEventContext();
	const event = $derived(context.event);
	const clock = createClock();
	const panelId = $props.id();

	const today = $derived(dayOf(clock.now, event.timezone));
	// L'heure d'ouverture de la page fixe le jour par défaut : il ne change pas sous les yeux.
	const openedAt = clock.now;
	const day = $derived(
		defaultDay(event.days, openedAt, event.timezone, page.url.searchParams.get('day'))
	);
	// La saisie filtre tout de suite ; l'URL suit après une courte pause, sans gêner la frappe.
	let typed = $state<string>();
	let typing: ReturnType<typeof setTimeout> | undefined;
	const filters = $derived.by(() => {
		const current = readFilters(page.url.searchParams);
		return typed === undefined ? current : { ...current, search: typed };
	});
	const active = $derived(countFilters(filters));

	const sessions = createQuery(async () => {
		const selected = day;
		if (!event.schedulePublished || !selected) return { day: '', member: [] as PublicSession[] };
		const data = await api(listPublicEventSessions(event.slug, { day: selected }));
		return { day: selected, member: collection<PublicSession>(data).member };
	});
	const locations = createQuery(async () =>
		event.schedulePublished
			? collection<PublicLocation>(await api(listPublicEventLocations(event.slug))).member
			: []
	);

	const all = $derived(sessions.data?.member ?? []);
	const visible = $derived(filterSessions(all, filters, locations.data ?? []));
	const live = $derived(day === today ? nowAndNext(all, clock.now) : { now: [], next: [] });
	// Un public choisi un autre jour reste proposé, pour pouvoir le retirer.
	const audiences = $derived([
		...new Set([...audiencesOf(all), ...(filters.audience ? [filters.audience] : [])])
	]);

	let filtersOpen = $state(false);

	function search(value: string) {
		typed = value;
		clearTimeout(typing);
		typing = setTimeout(() => navigate(day, filters), 300);
	}
	$effect(() => () => clearTimeout(typing));

	function navigate(nextDay: string | undefined, next: ScheduleFilters) {
		clearTimeout(typing);
		if (typed !== undefined) typed = next.search;
		// eslint-disable-next-line svelte/no-navigation-without-resolve -- même page, autres paramètres
		void goto(`${page.url.pathname}${writeFilters(nextDay, next)}`, {
			replace: true,
			reset: false
		});
	}
	const set = (change: Partial<ScheduleFilters>) => navigate(day, { ...filters, ...change });
</script>

<Page
	title={$_('site.schedule.title')}
	subtitle={event.name}
	breadcrumb={[
		{ label: $_('site.home.title'), to: '/' },
		{ label: event.name, to: `/e/${event.slug}` },
		{ label: $_('site.nav.schedule') }
	]}
>
	{#if !event.schedulePublished || !day}
		<ScheduleUnpublished {event} />
	{:else}
		<TimezoneNotice timeZone={event.timezone} at={`${day}T12:00:00Z`} />

		{#if event.days.length > 1}
			<DayTabs
				days={event.days}
				selected={day}
				{today}
				{panelId}
				onselect={(next) => navigate(next, filters)}
			/>
		{/if}

		<div
			id={panelId}
			role={event.days.length > 1 ? 'tabpanel' : undefined}
			aria-labelledby={event.days.length > 1 ? `${panelId}-${day}` : undefined}
			data-testid="schedule-day"
			data-day={day}
		>
			<div class="filters-toggle">
				<ActionButton
					kind="tertiary"
					size="field"
					write={false}
					testid="filters-toggle"
					onclick={() => (filtersOpen = !filtersOpen)}
				>
					{filtersOpen ? $_('site.filters.hide') : $_('site.filters.show')}{active > 0
						? ` (${active})`
						: ''}
				</ActionButton>
			</div>
			<form
				class={['filters', filtersOpen && 'open']}
				role="search"
				aria-label={$_('site.filters.label')}
				onsubmit={(submitted) => submitted.preventDefault()}
				data-testid="schedule-filters"
			>
				<div class="search">
					<Search
						labelText={$_('site.filters.search')}
						placeholder={$_('site.filters.search')}
						closeButtonLabelText={$_('ui.list.clearSearch')}
						bind:value={
							() => filters.search,
							(value: string | number | null | undefined) => search(String(value ?? ''))
						}
					/>
				</div>
				<Select
					labelText={$_('site.filters.type')}
					bind:selected={
						() => filters.type,
						(value: string | number | undefined) => set({ type: String(value ?? '') })
					}
				>
					<SelectItem value="" text={$_('ui.list.allValues')} />
					{#each ACTIVITY_TYPES as type (type)}
						<SelectItem value={type} text={$_(`site.types.${type}`)} />
					{/each}
				</Select>
				{#if audiences.length > 0}
					<Select
						labelText={$_('site.filters.audience')}
						bind:selected={
							() => filters.audience,
							(value: string | number | undefined) => set({ audience: String(value ?? '') })
						}
					>
						<SelectItem value="" text={$_('ui.list.allValues')} />
						{#each audiences as audience (audience)}
							<SelectItem value={audience} text={audience} />
						{/each}
					</Select>
				{/if}
				{#if locations.data && locations.data.length > 0}
					<Select
						labelText={$_('site.filters.location')}
						bind:selected={
							() => filters.locationId,
							(value: string | number | undefined) => set({ locationId: String(value ?? '') })
						}
					>
						<SelectItem value="" text={$_('ui.list.allValues')} />
						{#each locations.data as location (location.id)}
							<SelectItem value={location.id} text={location.fullName} />
						{/each}
					</Select>
				{/if}
				<div class="available">
					<Checkbox
						labelText={$_('site.filters.available')}
						bind:checked={() => filters.available, (value: boolean) => set({ available: value })}
					/>
				</div>
			</form>

			{#if live.now.length > 0 || live.next.length > 0}
				<section class="live" aria-label={$_('site.schedule.live')} data-testid="schedule-live">
					{#if live.now.length > 0}
						<h2>{$_('site.schedule.now')}</h2>
						<ul data-testid="schedule-now">
							{#each live.now as session (session.id)}
								<SessionItem {session} timeZone={event.timezone} now={clock.now} />
							{/each}
						</ul>
					{/if}
					{#if live.next.length > 0}
						<h2>{$_('site.schedule.next')}</h2>
						<ul data-testid="schedule-next">
							{#each live.next as session (session.id)}
								<SessionItem {session} timeZone={event.timezone} now={clock.now} />
							{/each}
						</ul>
					{/if}
				</section>
			{/if}

			<h2>{dayLabel(day, $locale ?? 'fr')}</h2>
			<QueryView query={sessions}>
				{#if all.length === 0 && !sessions.loading}
					<EmptyState title={$_('site.schedule.emptyDay')} />
				{:else}
					<p class="count" role="status" data-testid="schedule-count">
						{$_('site.schedule.count', { values: { count: visible.length } })}
					</p>
					{#if visible.length === 0 && !sessions.loading}
						<EmptyState title={$_('site.schedule.noMatch')} text={$_('site.schedule.noMatchText')}>
							{#snippet actions()}
								<ActionButton
									kind="tertiary"
									write={false}
									onclick={() => navigate(day, NO_FILTERS)}
								>
									{$_('ui.list.reset')}
								</ActionButton>
							{/snippet}
						</EmptyState>
					{/if}
					<div data-testid="schedule-list">
						<SessionList sessions={visible} timeZone={event.timezone} now={clock.now} />
					</div>
				{/if}
			</QueryView>
		</div>
	{/if}
</Page>

<style>
	h2 {
		margin: 1.5rem 0 0.5rem;
		font-size: 1.375rem;
		font-weight: 600;
	}
	.live {
		margin-bottom: 1.5rem;
		padding: 0 1rem 1rem;
		border: 2px solid var(--cds-link-primary, #0f62fe);
	}
	.live h2 {
		margin-top: 1rem;
		font-size: 1.125rem;
	}
	.live ul {
		display: grid;
		gap: 0.5rem;
	}
	.count {
		margin: 0;
		color: var(--cds-text-secondary, #525252);
	}
	.filters {
		display: none;
		gap: 1rem;
		margin-block: 1rem;
	}
	.filters.open {
		display: grid;
	}
	.filters-toggle {
		margin-bottom: 0.5rem;
	}
	@media (min-width: 42rem) {
		.filters-toggle {
			display: none;
		}
		.filters,
		.filters.open {
			display: grid;
			grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr));
			align-items: end;
		}
		.search {
			grid-column: 1 / -1;
			max-width: 30rem;
		}
		.available {
			padding-bottom: 0.5rem;
		}
	}
</style>
