<script lang="ts">
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { api_call, ApiError } from '#lib/api.ts';
	import NotFound from '#lib/components/display/NotFound.svelte';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import type { PublicEventView, VolunteerRegistrationPage } from '#lib/types.ts';
	import { formatDateMedium, formatDateRange } from '#lib/utils/format.ts';
	import EventDay from './EventDay.svelte';
	import VenueMap from './VenueMap.svelte';
	import { paths } from './paths.ts';

	interface Props {
		slug: string;
		/** Data already loaded by the route (`loadOr404`, Q-04); fetched here when absent. */
		initial?: PublicEventView | null;
	}

	let { slug, initial = null }: Props = $props();

	// Port of templates/event/event.html.twig (PUB-004, PUB-005).
	let view: PublicEventView | null = $state(null);
	let error: unknown = $state(null);
	let activeDay = $state(0);

	$effect(() => {
		const current = slug;
		view = null;
		error = null;
		activeDay = 0;
		(initial
			? Promise.resolve(initial)
			: api_call<PublicEventView>('get_public_event', { slug: current })
		)
			.then((data) => (view = data))
			.catch((e: unknown) => (error = e));
	});

	/** ARIA tabs pattern (F-28): arrows, Home and End move between days (roving tabindex). */
	function tabKeydown(event: KeyboardEvent, count: number) {
		const moves: Record<string, number> = {
			ArrowRight: activeDay + 1,
			ArrowLeft: activeDay - 1,
			Home: 0,
			End: count - 1
		};
		if (!(event.key in moves)) {
			return;
		}
		event.preventDefault();
		activeDay = (moves[event.key] + count) % count;
		document.getElementById(`day-tab-${activeDay}`)?.focus();
	}

	// docs/VOLUNTEERS.md C.4: "Become a volunteer" while the event takes applications, "My
	// volunteering" once the user applied. Optional: any failure just hides the buttons.
	let volunteering: VolunteerRegistrationPage | null = $state(null);
	$effect(() => {
		const current = slug;
		volunteering = null;
		Promise.resolve()
			.then(() =>
				api_call<VolunteerRegistrationPage>('get_volunteer_registration', { slug: current })
			)
			.then((result) => (volunteering = result ?? null))
			.catch(() => (volunteering = null));
	});

	let notFound = $derived(error instanceof ApiError && error.code === 'not_found');
</script>

<PageTitle parts={[view?.event.name]} />

{#if notFound}
	<NotFound
		message={$t('public.not_found.event')}
		href={paths.home($locale)}
		backLabel={$t('link.back_home')}
	/>
{:else if error}
	<div class="alert alert-danger" role="alert">{errorMessage(error, $t)}</div>
{:else if !view}
	<Spinner />
{:else}
	<div class="px-2 py-4 py-lg-5 text-center">
		<h1 class="display-5 fw-bold text-body-emphasis">{view.event.name}</h1>
		<p class="text-body-secondary">
			<i class="fas fa-calendar-days" aria-hidden="true"></i>
			{formatDateRange(view.event.starts_at, view.event.ends_at, $locale)}
			{#if view.event.venue_address || view.venue.name}
				<br />
				<i class="fas fa-location-dot" aria-hidden="true"></i>
				{view.venue.name}{view.event.venue_address ? `, ${view.event.venue_address}` : ''}
			{/if}
		</p>
		<div class="col-lg-8 mx-auto text-start text-lg-center text-pre-line">
			{view.event.description}
		</div>
		{#if volunteering?.application_status}
			<p class="mt-3">
				<a class="btn btn-outline-primary" href={paths.myVolunteering($locale, view.event.slug)}>
					<i class="fas fa-hand-holding-heart" aria-hidden="true"></i>
					{$t('volunteering.my.title')}
				</a>
			</p>
		{:else if volunteering?.is_open}
			<p class="mt-3">
				<a class="btn btn-primary" href={paths.volunteering($locale, view.event.slug)}>
					<i class="fas fa-hand-holding-heart" aria-hidden="true"></i>
					{$t('volunteering.public.become')}
				</a>
			</p>
		{/if}
		{#if view.venue.map_image}
			<VenueMap
				image={view.venue.map_image}
				width={view.venue.map_width}
				height={view.venue.map_height}
			/>
		{/if}
	</div>

	<h2 class="text-center mb-3">{$t('event.schedule')}</h2>
	{#if view.days.length === 0}
		<p class="text-center text-body-secondary">{$t('event.no_schedule')}</p>
	{:else}
		<!-- PUB-004 (SPEC D-5): one tab per day below `lg`, one column per day from `lg` as in legacy.
		     A single DOM serves both layouts: the tab list only shows below `lg`, the inactive day
		     panels are hidden below `lg` only (`d-none d-lg-block`), and each panel renders EventDay. -->
		<ul
			class="nav nav-tabs justify-content-center mb-3 d-lg-none"
			role="tablist"
			aria-label={$t('event.schedule')}
		>
			{#each view.days as day, index (day.date)}
				<li class="nav-item" role="presentation">
					<button
						type="button"
						class="nav-link"
						class:active={activeDay === index}
						id="day-tab-{index}"
						role="tab"
						aria-selected={activeDay === index}
						aria-controls="day-panel-{index}"
						tabindex={activeDay === index ? 0 : -1}
						onclick={() => (activeDay = index)}
						onkeydown={(event) => tabKeydown(event, view?.days.length ?? 1)}
					>
						{formatDateMedium(day.date, $locale)}
					</button>
				</li>
			{/each}
		</ul>
		<div class="row g-4">
			{#each view.days as day, index (day.date)}
				<div
					id="day-panel-{index}"
					class="col-12 col-lg"
					class:d-none={activeDay !== index}
					class:d-lg-block={activeDay !== index}
					role="tabpanel"
					aria-labelledby="day-tab-{index}"
					tabindex="0"
				>
					<h3 class="h4 text-center d-none d-lg-block">{formatDateMedium(day.date, $locale)}</h3>
					<EventDay {day} event={view.event} />
				</div>
			{/each}
		</div>
	{/if}
{/if}
