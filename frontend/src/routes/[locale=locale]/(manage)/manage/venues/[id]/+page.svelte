<script lang="ts">
	/**
	 * Informations d'un lieu (FS LIEU-03) : nom, adresse, coordonnées, accès et accessibilité ;
	 * évènements accueillis (LIEU-01, lecture bornée SEC-21) ; duplication (LIEU-08) et suppression
	 * (LIEU-09, refusée tant qu'un évènement utilise le lieu).
	 */
	import { Modal, TextInput } from 'carbon-components-svelte';
	import { locale, _ } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { api, ValidationError } from '#lib/api/errors.ts';
	import {
		deleteVenue,
		duplicateVenue,
		listVenueHostedEvents
	} from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { HostedEventJsonld, VenueForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE, localizePath } from '#lib/i18n/index.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirmDeletion, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { violationMessage } from '#lib/ui/form/form.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { collection } from '#lib/ui/list/hydra.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import BlockedNotice from '#lib/venues/BlockedNotice.svelte';
	import { blockersOf, type Blockers } from '#lib/venues/conflicts.ts';
	import { notifyVenueError, venueErrorText } from '#lib/venues/errors.ts';
	import VenueInfoForm from '#lib/venues/VenueInfoForm.svelte';
	import VenuePage from '#lib/venues/VenuePage.svelte';

	const venueId = $derived(page.params.id ?? '');
	const hosted = createQuery(() => api(listVenueHostedEvents(venueId, { itemsPerPage: 100 })));

	let blocked = $state<Blockers>();
	let duplicating = $state(false);
	let copyName = $state('');
	let copyError = $state<string>();
	let copyBusy = $state(false);

	const navigate = (path: string) =>
		// eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin préfixé par la langue
		goto(localizePath(page.params.locale ?? 'fr', path));

	async function remove(venue: VenueForManagerJsonld) {
		blocked = undefined;
		if (
			!(await confirmDeletion(
				venue.name,
				$_('venues.delete.text', { values: { name: venue.name } })
			))
		)
			return;
		try {
			await api(deleteVenue(venue.id));
			notifySuccess($_('venues.delete.done', { values: { name: venue.name } }));
			await navigate('/manage/venues');
		} catch (error) {
			blocked = blockersOf(error);
			if (!blocked) notifyVenueError(error);
		}
	}

	function openDuplicate(venue: VenueForManagerJsonld) {
		copyName = $_('venues.duplicate.defaultName', { values: { name: venue.name } }).slice(0, 120);
		copyError = undefined;
		duplicating = true;
	}

	async function duplicate() {
		if (copyBusy) return;
		if (copyName.trim() === '') {
			copyError = $_('venues.form.nameRequired');
			return;
		}
		copyBusy = true;
		try {
			const copy = await api(duplicateVenue(venueId, { name: copyName.trim() }));
			duplicating = false;
			notifySuccess($_('venues.duplicate.done', { values: { name: copy.name } }));
			await navigate(`/manage/venues/${copy.id}`);
		} catch (error) {
			const violation = error instanceof ValidationError ? error.violations[0] : undefined;
			copyError = violation ? violationMessage(violation) : venueErrorText(error);
		} finally {
			copyBusy = false;
		}
	}

	const eventDates = (event: HostedEventJsonld) =>
		event.startsAt && event.endsAt
			? $_('venues.hosted.dates', {
					values: {
						start: formatDate(
							event.startsAt,
							$locale ?? DEFAULT_LOCALE,
							event.timezone ?? undefined
						),
						end: formatDate(event.endsAt, $locale ?? DEFAULT_LOCALE, event.timezone ?? undefined)
					}
				})
			: '';
</script>

{#key venueId}
	<VenuePage {venueId} section="info">
		{#snippet children(venue, reload)}
			<section aria-labelledby="venue-info-title">
				<h2 id="venue-info-title">{$_('venues.info.title')}</h2>
				<VenueInfoForm {venue} onsaved={reload} />
			</section>

			<section aria-labelledby="venue-hosted-title">
				<h2 id="venue-hosted-title">{$_('venues.hosted.title')}</h2>
				<QueryView
					query={hosted}
					isEmpty={(data) => collection(data).member.length === 0}
					emptyTitle={$_('venues.hosted.empty')}
				>
					{#snippet children(data)}
						<ul class="hosted" data-testid="hosted-events">
							{#each collection<HostedEventJsonld>(data).member as event, index (index)}
								<li>
									{#if event.name}
										{#if event.managed && event.eventId}
											<AppLink to={`/manage/events/${event.eventId}`} class="bx--link">
												<strong>{event.name}</strong>
											</AppLink>
										{:else}
											<strong>{event.name}</strong>
										{/if}
										<span>{eventDates(event)}</span>
										{#if !event.published}<span>{$_('venues.hosted.draft')}</span>{/if}
									{:else}
										<em>{$_('venues.hosted.unpublished')}</em>
									{/if}
								</li>
							{/each}
						</ul>
					{/snippet}
				</QueryView>
			</section>

			<section aria-labelledby="venue-danger-title">
				<h2 id="venue-danger-title">{$_('venues.danger.title')}</h2>
				{#if blocked}
					<BlockedNotice
						title={$_('venues.delete.blocked', { values: { name: venue.name } })}
						blockers={blocked}
						onclose={() => (blocked = undefined)}
					/>
				{/if}
				<div class="row">
					{#if session.can('venues.create')}
						<ActionButton
							kind="tertiary"
							onclick={() => openDuplicate(venue)}
							testid="venue-duplicate"
						>
							{$_('venues.duplicate.button')}
						</ActionButton>
					{/if}
					<ActionButton
						kind="danger-tertiary"
						onclick={() => void remove(venue)}
						testid="venue-delete"
					>
						{$_('venues.delete.button')}
					</ActionButton>
				</div>
				<p class="hint">{$_('venues.danger.help')}</p>
			</section>
		{/snippet}
	</VenuePage>
{/key}

{#if duplicating}
	<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
	<Modal
		open
		hasForm
		size="sm"
		modalHeading={$_('venues.duplicate.title')}
		primaryButtonText={$_('venues.duplicate.button')}
		primaryButtonDisabled={copyBusy}
		secondaryButtonText={$_('ui.confirm.cancel')}
		iconDescription={$_('ui.close')}
		selectorPrimaryFocus="#venue-copy-name"
		data-testid="venue-duplicate-modal"
		on:click:button--secondary={() => (duplicating = false)}
		on:close={() => (duplicating = false)}
		on:submit={() => void duplicate()}
	>
		<p class="hint">{$_('venues.duplicate.text')}</p>
		<TextInput
			id="venue-copy-name"
			labelText={$_('venues.duplicate.name')}
			maxlength={LIMITS.name}
			required
			invalid={Boolean(copyError)}
			invalidText={copyError ?? ''}
			aria-describedby={copyError ? 'error-venue-copy-name' : undefined}
			bind:value={copyName}
		/>
	</Modal>
{/if}

<style>
	section {
		margin-block: 2.5rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.hosted {
		max-width: 44rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.hosted li {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1rem;
		padding: 0.75rem 1rem;
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.row {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
	.hint {
		max-width: 44rem;
		margin-block: 0.5rem;
		color: var(--cds-text-secondary, #525252);
	}
</style>
