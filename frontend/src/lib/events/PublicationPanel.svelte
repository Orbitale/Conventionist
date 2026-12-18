<script lang="ts">
	/**
	 * Mise en ligne en DEUX gestes distincts (FS EVT-06, EVT-14) : la page publique de
	 * l'évènement, puis son programme. Chacun a sa liste de contrôle et son retour en arrière.
	 */
	import CheckmarkFilled from 'carbon-icons-svelte/lib/CheckmarkFilled.svelte';
	import WarningAltFilled from 'carbon-icons-svelte/lib/WarningAltFilled.svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		getEventPublicationChecklist,
		publishEvent,
		publishEventSchedule,
		unpublishEvent,
		unpublishEventSchedule
	} from '#lib/api/generated/endpoints/event/event.ts';
	import type { ChecklistItemJsonld } from '#lib/api/generated/model/index.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';
	import { conflictCode, conflictNumber, notifyEventError } from './errors.ts';
	import { useEvent } from './workspace.svelte.ts';

	const workspace = useEvent();
	const uid = $props.id();
	const event = $derived(workspace.event);
	const base = $derived(`/manage/events/${workspace.id}`);
	const online = $derived(event.status === 'published');

	const checklist = createQuery(() => {
		void event.version;
		return api(getEventPublicationChecklist(workspace.id));
	});

	/** Où corriger un point manquant. */
	const FIXES: Record<string, string> = {
		venue_set: '/settings/dates',
		dates_consistent: '/settings/dates',
		description_set: '/settings',
		slug_available: '/settings',
		visible_session: '/schedule'
	};

	let busy = $state(false);

	async function act(run: () => Promise<typeof event>, message: string) {
		busy = true;
		try {
			workspace.set(await run());
			notifySuccess($_(message, { values: { name: event.name } }));
		} catch (error) {
			notifyEventError(error);
			await workspace.reload();
		} finally {
			busy = false;
		}
	}

	/** Retrait : le serveur demande une confirmation s'il y a déjà des inscriptions. */
	async function retract(kind: 'event' | 'schedule') {
		const send = (accepted: boolean) => {
			const input = { version: event.version, confirm: accepted };
			return api(
				kind === 'event'
					? unpublishEvent(workspace.id, input)
					: unpublishEventSchedule(workspace.id, input)
			);
		};
		const done = `events.publication.${kind}.retracted`;
		const agreed = await confirm({
			title: $_(`events.publication.${kind}.retractTitle`),
			message: $_(`events.publication.${kind}.retractText`),
			danger: true,
			confirmLabel: $_(`events.publication.${kind}.retract`)
		});
		if (!agreed) return;
		await act(async () => {
			try {
				return await send(false);
			} catch (error) {
				if (conflictCode(error) !== 'confirmation_required') throw error;
				const insist = await confirm({
					title: $_(`events.publication.${kind}.retractTitle`),
					message: $_('events.publication.retractPeople', {
						values: {
							registrations: conflictNumber(error, 'registrationCount'),
							volunteers: conflictNumber(error, 'volunteerCount')
						}
					}),
					danger: true,
					confirmLabel: $_('events.publication.retractAnyway')
				});
				if (!insist) return event;
				return send(true);
			}
		}, done);
	}

	const missing = (items: ChecklistItemJsonld[]) => items.filter((item) => !item.ok).length;
</script>

{#snippet list(items: ChecklistItemJsonld[])}
	<ul class="checklist">
		{#each items as item (item.code)}
			<li data-testid="check-{item.code}" data-ok={item.ok}>
				{#if item.ok}
					<CheckmarkFilled size={20} class="ok" aria-hidden="true" />
					<span>
						{$_(`events.checklist.${item.code}`)}
						<span class="bx--visually-hidden">{$_('events.checklist.ok')}</span>
					</span>
				{:else}
					<WarningAltFilled size={20} class="missing" aria-hidden="true" />
					<span>
						{$_(`events.checklist.${item.code}`)} — {$_('events.checklist.missing')}
						<AppLink to={base + (FIXES[item.code] ?? '')}>{$_('events.checklist.fix')}</AppLink>
					</span>
				{/if}
			</li>
		{/each}
	</ul>
{/snippet}

<QueryView query={checklist}>
	{#snippet children(data)}
		<div class="steps">
			<section aria-labelledby="{uid}-event" data-testid="publication-event">
				<h3 id="{uid}-event">{$_('events.publication.event.title')}</h3>
				{#if online}
					<p>{$_('events.publication.event.on')}</p>
					<p>
						<AppLink to={`/e/${event.slug}`}>{$_('events.publication.event.view')}</AppLink>
					</p>
					<ActionButton
						kind="tertiary"
						size="field"
						loading={busy}
						onclick={() => void retract('event')}
						testid="event-unpublish"
					>
						{$_('events.publication.event.retract')}
					</ActionButton>
				{:else}
					<p>{$_('events.publication.event.off')}</p>
					{@render list(data.eventItems)}
					<ActionButton
						size="field"
						loading={busy}
						disabled={missing(data.eventItems) > 0 || event.status !== 'draft'}
						onclick={() =>
							void act(
								() => api(publishEvent(workspace.id, { version: event.version })),
								'events.publication.event.published'
							)}
						testid="event-publish"
					>
						{$_('events.publication.event.publish')}
					</ActionButton>
				{/if}
			</section>

			<section aria-labelledby="{uid}-schedule" data-testid="publication-schedule">
				<h3 id="{uid}-schedule">{$_('events.publication.schedule.title')}</h3>
				{#if event.schedulePublished}
					<p>
						{$_(
							online
								? 'events.publication.schedule.on'
								: 'events.publication.schedule.onButEventOffline'
						)}
					</p>
					<ActionButton
						kind="tertiary"
						size="field"
						loading={busy}
						onclick={() => void retract('schedule')}
						testid="schedule-unpublish"
					>
						{$_('events.publication.schedule.retract')}
					</ActionButton>
				{:else}
					<p>{$_('events.publication.schedule.off')}</p>
					{@render list(data.scheduleItems)}
					<ActionButton
						size="field"
						loading={busy}
						disabled={missing(data.scheduleItems) > 0 || event.status === 'archived'}
						onclick={() =>
							void act(
								() => api(publishEventSchedule(workspace.id, { version: event.version })),
								'events.publication.schedule.published'
							)}
						testid="schedule-publish"
					>
						{$_('events.publication.schedule.publish')}
					</ActionButton>
				{/if}
			</section>
		</div>
	{/snippet}
</QueryView>

<style>
	.steps {
		display: grid;
		grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr));
		gap: 1rem;
	}
	section {
		display: flex;
		flex-direction: column;
		gap: 0.75rem;
		align-items: flex-start;
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
	}
	h3 {
		font-size: 1rem;
		font-weight: 600;
	}
	.checklist {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.checklist li {
		display: flex;
		gap: 0.5rem;
		align-items: flex-start;
		padding-block: 0.25rem;
	}
	.checklist :global(svg) {
		flex: none;
	}
	.checklist :global(.ok) {
		fill: var(--cds-support-success, #24a148);
	}
	.checklist :global(.missing) {
		fill: var(--cds-text-secondary, #525252);
	}
</style>
