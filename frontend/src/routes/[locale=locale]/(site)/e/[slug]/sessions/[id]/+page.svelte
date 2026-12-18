<script lang="ts">
	/** Fiche d'une séance (FS PUB-06) et inscription (INS-01, INS-10). */
	import { _, locale } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api, NotFoundError } from '#lib/api/errors.ts';
	import { getPublicSession } from '#lib/api/generated/endpoints/schedule/schedule.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { localizePath } from '#lib/i18n/index.ts';
	import MapView from '#lib/maps/MapView.svelte';
	import RichText from '#lib/session/RichText.svelte';
	import { loginPath } from '#lib/session/return-path.ts';
	import { session as auth } from '#lib/session/session.svelte.ts';
	import { createClock } from '#lib/site/clock.svelte.ts';
	import { getEventContext } from '#lib/site/event-context.ts';
	import { dayLabel } from '#lib/site/format.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import Panel from '#lib/site/Panel.svelte';
	import { findPlace, loadPlaces } from '#lib/site/place.ts';
	import PlaceLink from '#lib/site/PlaceLink.svelte';
	import { loadPublicImage } from '#lib/site/public-file.ts';
	import RegistrationForm from '#lib/site/RegistrationForm.svelte';
	import { dayOf, sessionState } from '#lib/site/schedule.ts';
	import { durationText, hoursText, typeText } from '#lib/site/session-text.ts';
	import SessionBadge from '#lib/site/SessionBadge.svelte';
	import TimezoneNotice from '#lib/site/TimezoneNotice.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Page from '#lib/ui/Page.svelte';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const context = getEventContext();
	const event = $derived(context.event);
	const base = $derived(`/e/${event.slug}`);
	const clock = createClock();
	const id = $derived(page.params.id ?? '');

	const query = createQuery(() => api(getPublicSession(id)));
	// Une séance d'un autre évènement ne s'affiche pas sous celui-ci.
	const session = $derived(
		query.data?.eventSlug === event.slug && query.data.id === id ? query.data : undefined
	);
	const missing = $derived(
		query.error instanceof NotFoundError || (query.data?.id === id && session === undefined)
	);
	const status = $derived(session ? sessionState(session, clock.now) : undefined);
	const day = $derived(session ? dayOf(session.startsAt, event.timezone) : '');

	/** Un envoi a eu lieu : son résultat reste affiché même si la séance devient complète. */
	let submitted = $state(false);

	const places = createQuery(() => loadPlaces(event));
	/** Plan où figure la séance : son emplacement, à défaut la salle ou l'étage qui le contient. */
	const place = $derived.by(() => {
		const found =
			session && places.data
				? findPlace(places.data.maps, places.data.locations, session.locationId)
				: undefined;
		if (!found) return undefined;
		const elements = found.map.elements.filter(({ locationId }) => locationId === found.locationId);
		return { ...found.map, elements };
	});
</script>

<!-- Seuls le chargement et l'erreur passent par QueryView : la page affiche les données. -->
{#snippet nothing()}{/snippet}

{#if missing}
	<Page title={$_('site.session.notFound')}>
		<p class="missing">{$_('site.session.notFoundText')}</p>
		<LinkButton to={`${base}/schedule`}>{$_('site.location.all')}</LinkButton>
	</Page>
{:else if session}
	<Page
		title={session.title}
		subtitle={`${typeText(session, $_)} — ${event.name}`}
		breadcrumb={[
			{ label: $_('site.home.title'), to: '/' },
			{ label: event.name, to: base },
			{ label: $_('site.nav.schedule'), to: `${base}/schedule?day=${day}` },
			{ label: session.title }
		]}
	>
		<div class="columns">
			<div class="main">
				<dl data-testid="session-facts">
					<dt>{$_('public.manage.when')}</dt>
					<dd>
						<strong>{dayLabel(day, $locale ?? 'fr')}</strong><br />
						<strong>{hoursText(session, event.timezone, $_)}</strong>
						({durationText(session)})
					</dd>
					<dt>{$_('public.manage.where')}</dt>
					<dd>
						<AppLink to={`${base}/locations/${session.locationId}`} class="bx--link">
							{session.locationFullName}
						</AppLink><br />
						<PlaceLink
							slug={event.slug}
							places={places.data}
							locationId={session.locationId}
							name={session.locationFullName}
						/>
					</dd>
					{#if session.hosts.length > 0}
						<dt>{$_('site.session.hosts')}</dt>
						<dd>{session.hosts.join(', ')}</dd>
					{/if}
					{#if session.audience}
						<dt>{$_('site.filters.audience')}</dt>
						<dd>{session.audience}</dd>
					{/if}
					<dt>{$_('site.session.seats')}</dt>
					<dd><SessionBadge {session} now={clock.now} /></dd>
				</dl>
				<TimezoneNotice timeZone={event.timezone} at={session.startsAt} />
				{#if session.description}<RichText html={session.description} />{/if}
			</div>

			<section class="register" aria-labelledby="register" data-testid="session-register">
				<h2 id="register">{$_('public.register.title')}</h2>
				{#if status === 'cancelled'}
					<Panel title={$_('public.register.cancelled')} tone="error">
						<p>{session.cancellationReason || $_('public.register.cancelledText')}</p>
					</Panel>
				{:else if status === 'finished' || status === 'ongoing'}
					<p>{$_(`public.register.${status}`)}</p>
				{:else if status === 'free'}
					<p>{$_('public.register.free')}</p>
				{:else if status === 'closed'}
					<Panel title={$_('public.register.closed')}>
						<p>{$_('public.register.closedText')}</p>
					</Panel>
				{:else if event.accountRequiredForRegistration && !auth.authenticated}
					<Panel title={$_('public.register.accountRequired')}>
						<p>{$_('public.register.accountRequiredText')}</p>
						<p>
							<!-- eslint-disable svelte/no-navigation-without-resolve -- chemin interne du socle -->
							<a class="bx--link" href={loginPath($locale ?? 'fr', page.url.pathname)}>
								{$_('nav.account.login')}
							</a>
							<!-- eslint-enable svelte/no-navigation-without-resolve -->
						</p>
					</Panel>
				{:else}
					{#if status === 'full'}
						<Panel title={$_('public.register.full')} tone="warning" testid="session-full">
							<p>{$_('public.register.fullText')}</p>
						</Panel>
					{/if}
					<!-- Reste monté si la dernière place vient d'être prise : la confirmation s'affiche. -->
					<div hidden={status === 'full' && !submitted}>
						{#key auth.authenticated}
							<RegistrationForm
								{session}
								onchange={() => {
									submitted = true;
									void query.reload();
								}}
							/>
						{/key}
					</div>
				{/if}
				<p class="recover">
					{$_('site.home.registered')}
					<AppLink to="/registrations" class="bx--link">{$_('site.home.recover')}</AppLink>
				</p>
			</section>
		</div>

		{#if place}
			<section class="map" aria-labelledby="map">
				<h2 id="map">{$_('site.session.map')}</h2>
				<MapView
					map={place}
					exportSlug={event.slug}
					headingLevel={3}
					exclusivePrint={false}
					loadImage={loadPublicImage}
					hrefFor={place.scheduleLinks
						? (element) => localizePath($locale ?? 'fr', `${base}/locations/${element.locationId}`)
						: undefined}
				/>
			</section>
		{/if}
	</Page>
{:else}
	<QueryView {query} children={nothing} />
{/if}

<style>
	.columns {
		display: grid;
		gap: 1.5rem 3rem;
	}
	.main,
	.register {
		min-width: 0;
	}
	h2 {
		margin: 0 0 1rem;
		font-size: 1.375rem;
		font-weight: 600;
	}
	dt {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	dd {
		margin: 0 0 0.75rem;
		overflow-wrap: anywhere;
	}
	dd :global(.bx--link),
	.recover :global(.bx--link) {
		font-size: inherit;
	}
	.recover {
		margin-top: 1.5rem;
		font-size: 0.875rem;
	}
	.map {
		margin-top: 2.5rem;
	}
	.missing {
		margin-bottom: 1rem;
	}
	@media (min-width: 66rem) {
		.columns {
			grid-template-columns: 1fr 1fr;
		}
	}
</style>
