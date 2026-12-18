<script lang="ts">
	/**
	 * Publication, aperçu et fin de vie d'un évènement (FS EVT-06, EVT-11, EVT-13, EVT-14) :
	 * mise en ligne, aperçu de la page publique, archivage, anonymisation, suppression.
	 */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import {
		anonymizeEvent,
		archiveEvent,
		deleteEvent,
		getEventPreview,
		unarchiveEvent
	} from '#lib/api/generated/endpoints/event/event.ts';
	import { createQuery } from '#lib/api/query.svelte.ts';
	import { notifyEventError } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import { navigate } from '#lib/events/navigate.ts';
	import PublicationPanel from '#lib/events/PublicationPanel.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { formatDate } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE } from '#lib/i18n/index.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import EventOverview from '#lib/site/EventOverview.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { confirm, notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import QueryView from '#lib/ui/states/QueryView.svelte';

	const workspace = useEvent();
	const event = $derived(workspace.event);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	let busy = $state(false);

	const preview = createQuery(() => {
		void workspace.event.version;
		return api(getEventPreview(workspace.id));
	});

	async function act(name: 'archive' | 'unarchive' | 'anonymize' | 'delete') {
		const values = { name: event.name };
		const agreed = await confirm({
			title: $_(`events.lifecycle.${name}.title`, { values }),
			message: $_(`events.lifecycle.${name}.confirm`, { values }),
			danger: name !== 'unarchive',
			confirmLabel: $_(`events.lifecycle.${name}.action`)
		});
		if (!agreed) return;
		busy = true;
		const { version } = event;
		try {
			if (name === 'delete') {
				await withReauthentication(() => api(deleteEvent(workspace.id)));
				notifySuccess($_('events.lifecycle.delete.done', { values }));
				await navigate('/manage/events');
				return;
			}
			workspace.set(
				await withReauthentication(() =>
					api(
						name === 'archive'
							? archiveEvent(workspace.id, { version })
							: name === 'unarchive'
								? unarchiveEvent(workspace.id, { version })
								: anonymizeEvent(workspace.id, { version, confirm: true })
					)
				)
			);
			notifySuccess($_(`events.lifecycle.${name}.done`, { values }));
		} catch (error) {
			notifyEventError(error);
		} finally {
			busy = false;
		}
	}
</script>

{#snippet block(name: 'archive' | 'unarchive' | 'anonymize' | 'delete', disabled = false)}
	<div class="block">
		<div>
			<h3>{$_(`events.lifecycle.${name}.heading`)}</h3>
			<p class="muted">{$_(`events.lifecycle.${name}.help`)}</p>
		</div>
		<ActionButton
			kind={name === 'unarchive' ? 'tertiary' : 'danger-tertiary'}
			size="field"
			{disabled}
			loading={busy}
			onclick={() => void act(name)}
			testid="event-{name}"
		>
			{$_(`events.lifecycle.${name}.action`)}
		</ActionButton>
	</div>
{/snippet}

<EventPage title={$_('events.publication.title')} section="settings">
	{#if !workspace.readonly}
		<section aria-labelledby="online-title">
			<h2 id="online-title">{$_('events.publication.online')}</h2>
			<PublicationPanel />
		</section>
	{/if}

	<section aria-labelledby="preview-title">
		<h2 id="preview-title">{$_('events.publication.preview')}</h2>
		<p class="muted">{$_('events.publication.previewHelp')}</p>
		<QueryView query={preview}>
			{#snippet children(data)}
				<article class="preview" data-testid="event-preview">
					<h3>{data.name}</h3>
					<EventOverview event={data} preview headingLevel={4} />
				</article>
			{/snippet}
		</QueryView>
	</section>

	<section aria-labelledby="life-title">
		<h2 id="life-title">{$_('events.lifecycle.title')}</h2>
		{#if workspace.readonly}
			{@render block('unarchive')}
		{:else}
			{@render block('archive')}
		{/if}
		{#if event.anonymizedAt}
			<p class="block muted">
				{$_('events.lifecycle.anonymized', {
					values: { date: formatDate(event.anonymizedAt, lang, event.timezone) }
				})}
			</p>
		{:else}
			{@render block('anonymize', !event.finished)}
		{/if}
		{#if event.status === 'draft'}{@render block('delete')}{/if}
	</section>
</EventPage>

<style>
	section {
		margin-bottom: 3rem;
	}
	h2 {
		margin-bottom: 0.75rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	h3 {
		font-size: 1rem;
		font-weight: 600;
	}
	.muted {
		max-width: 44rem;
		color: var(--cds-text-secondary, #525252);
	}
	.preview {
		max-width: 66rem;
		margin-top: 1rem;
		padding: 1rem;
		border: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.preview h3 {
		margin-bottom: 0.75rem;
		font-size: 1.5rem;
		font-weight: 400;
		overflow-wrap: anywhere;
	}
	.block {
		display: flex;
		flex-wrap: wrap;
		gap: 0.75rem 2rem;
		align-items: center;
		justify-content: space-between;
		padding-block: 1rem;
		border-top: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.block > div {
		flex: 1 1 18rem;
	}
</style>
