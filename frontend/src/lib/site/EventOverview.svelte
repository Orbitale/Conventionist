<script lang="ts">
	/**
	 * Corps de la page publique d'un évènement (FS PUB-02), sans le titre : appels à l'action,
	 * présentation, infos pratiques, plans, programme. Ne lit RIEN : tout arrive par les propriétés,
	 * pour servir aussi à l'aperçu avant publication (FS EVT-06) :
	 *
	 *     <EventOverview {event} preview headingLevel={4} />
	 *
	 * `preview` : les boutons sont montrés mais inactifs (leurs pages n'existent pas encore), et
	 * l'affiche est lue avec les droits du compte.
	 */
	import type { Snippet } from 'svelte';
	import { _, locale } from 'svelte-i18n';
	import { proposePath } from '#lib/activities/draft.ts';
	import ApiImage from '#lib/api/ApiImage.svelte';
	import ExternalLink from '#lib/session/ExternalLink.svelte';
	import RichText from '#lib/session/RichText.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { eventDates } from './format.ts';
	import LinkButton from './LinkButton.svelte';
	import PublicImage from './PublicImage.svelte';
	import { timeOf } from './schedule.ts';
	import TimezoneNotice from './TimezoneNotice.svelte';
	import type { PublicEvent } from './types.ts';

	let {
		event,
		preview = false,
		headingLevel = 2,
		maps = undefined,
		schedule = undefined
	}: {
		event: PublicEvent;
		preview?: boolean;
		/** Niveau des titres « Infos pratiques », « Plans » et « Programme ». */
		headingLevel?: 2 | 3 | 4;
		/** Plans affichés ; absent : pas de rubrique « Plans ». */
		maps?: Snippet;
		/** Extrait du programme, montré seulement s'il est publié. */
		schedule?: Snippet;
	} = $props();

	const uid = $props.id();
	const base = $derived(`/e/${event.slug}`);
	const heading = $derived(`h${headingLevel}`);
	const actions = $derived([
		...(event.schedulePublished
			? [
					{
						to: `${base}/schedule`,
						label: $_('site.event.seeSchedule'),
						testid: 'event-schedule'
					}
				]
			: []),
		...(event.volunteerApplicationsOpen
			? [
					{
						to: `${base}/volunteer`,
						label: $_('site.event.volunteer'),
						testid: 'event-volunteer'
					}
				]
			: []),
		...(event.proposalsOpen
			? [
					{
						to: proposePath(event.slug),
						label: $_('site.event.propose'),
						testid: 'event-propose'
					}
				]
			: [])
	]);
	/** Le programme est l'action principale ; bénévolat et propositions sont secondaires. */
	const kindOf = (testid: string) => (testid === 'event-schedule' ? 'primary' : 'tertiary');
</script>

{#if event.finished}<p class="finished">{$_('site.event.finished')}</p>{/if}

{#if actions.length > 0}
	<div class="actions">
		{#each actions as { to, label, testid } (testid)}
			{#if preview}
				<ActionButton kind={kindOf(testid)} write={false} disabled {testid}>{label}</ActionButton>
			{:else}
				<LinkButton {to} kind={kindOf(testid)} {testid}>{label}</LinkButton>
			{/if}
		{/each}
	</div>
{/if}

<div class="columns">
	<div class="main">
		{#if event.coverId}
			<div class="cover">
				{#if preview}
					<ApiImage src={`/api/files/${encodeURIComponent(event.coverId)}`} alt="" />
				{:else}
					<PublicImage imageId={event.coverId} />
				{/if}
			</div>
		{/if}
		{#if event.description}<RichText html={event.description} />{/if}
	</div>
	<section class="practical" aria-labelledby={`${uid}-practical`} data-testid="event-practical">
		<svelte:element this={heading} class="heading" id={`${uid}-practical`}>
			{$_('site.event.practical')}
		</svelte:element>
		<dl>
			<dt>{$_('site.event.dates')}</dt>
			<dd>
				{eventDates(event, event.timezone, $locale ?? 'fr')}<br />
				{$_('site.event.hours', {
					values: {
						start: timeOf(event.startsAt, event.timezone),
						end: timeOf(event.endsAt, event.timezone)
					}
				})}
			</dd>
			<dt>{$_('site.event.venue')}</dt>
			<dd>
				{event.venueName}<br />{event.venueAddress}{#if event.venueCity}<br />{event.venueCity}{/if}
			</dd>
			{#if event.venueAccessInfo}
				<dt>{$_('site.event.access')}</dt>
				<dd class="text">{event.venueAccessInfo}</dd>
			{/if}
			<dt>{$_('site.event.accessibility')}</dt>
			<dd class="text">
				{event.venueAccessibilityInfo || $_('site.event.accessibilityMissing')}
			</dd>
			{#if event.ticketingUrl}
				<dt>{$_('site.event.ticketing')}</dt>
				<dd>
					<ExternalLink href={event.ticketingUrl} showHost>
						{$_('site.event.ticketingLink')}
					</ExternalLink>
				</dd>
			{/if}
			{#if event.contactEmail}
				<dt>{$_('site.event.contact')}</dt>
				<dd>
					<ExternalLink href={`mailto:${event.contactEmail}`}>{event.contactEmail}</ExternalLink>
				</dd>
			{/if}
		</dl>
		<TimezoneNotice timeZone={event.timezone} at={event.startsAt} />
	</section>
</div>

{#if maps}
	<section class="block" aria-labelledby={`${uid}-maps`} data-testid="event-maps">
		<svelte:element this={heading} class="heading" id={`${uid}-maps`}>
			{$_('site.maps.title')}
		</svelte:element>
		{@render maps()}
	</section>
{/if}

<section class="block" aria-labelledby={`${uid}-program`} data-testid="event-program">
	<svelte:element this={heading} class="heading" id={`${uid}-program`}>
		{event.schedulePublished ? $_('site.schedule.title') : $_('site.schedule.soon')}
	</svelte:element>
	{#if !event.schedulePublished}
		<p>{$_('site.schedule.unpublishedText')}</p>
	{:else}
		{@render schedule?.()}
	{/if}
</section>

<style>
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem;
		margin-bottom: 1.5rem;
	}
	.finished {
		margin-bottom: 1rem;
		font-weight: 600;
	}
	.columns {
		display: grid;
		gap: 1.5rem;
	}
	.main {
		min-width: 0;
		max-width: 44rem;
	}
	.cover {
		aspect-ratio: 16 / 7;
		margin-bottom: 1rem;
		overflow: hidden;
		background: var(--cds-border-subtle, #e0e0e0);
	}
	.cover :global(img) {
		display: block;
		width: 100%;
		height: 100%;
		object-fit: cover;
	}
	.practical {
		align-self: start;
		padding: 1rem;
		background: var(--cds-layer, #f4f4f4);
	}
	.block {
		margin-top: 2.5rem;
	}
	.heading {
		margin: 0 0 1rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	dt {
		font-weight: 600;
	}
	dd {
		margin: 0 0 1rem;
		overflow-wrap: anywhere;
	}
	.text {
		white-space: pre-line;
	}
	@media (min-width: 66rem) {
		.columns {
			grid-template-columns: minmax(0, 2fr) minmax(18rem, 1fr);
		}
	}
</style>
