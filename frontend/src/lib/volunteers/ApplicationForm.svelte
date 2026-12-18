<script lang="ts">
	/** Formulaire public de candidature : ouvert ou fermé, son adresse à partager (FS BENO-05). */
	import { CopyButton } from 'carbon-components-svelte';
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { updateEventSettings } from '#lib/api/generated/endpoints/event/event.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { DEFAULT_LOCALE, localizePath } from '#lib/i18n/index.ts';
	import { siteUrl } from '#lib/instances/site-url.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import { volunteerErrors } from './errors.ts';

	let { publicPosts }: { publicPosts: number } = $props();

	const workspace = useEvent();
	const event = $derived(workspace.event);
	const lang = $derived($locale ?? DEFAULT_LOCALE);
	const url = $derived(siteUrl() + localizePath(lang, `/e/${workspace.event.slug}/volunteer`));
	let busy = $state(false);

	async function toggle() {
		busy = true;
		const open = !event.volunteerApplicationsOpen;
		try {
			workspace.set(
				await api(
					updateEventSettings(workspace.id, {
						proposalsOpen: event.proposalsOpen,
						proposalsDeadline: event.proposalsDeadline ?? null,
						registrationsOpen: event.registrationsOpen,
						registrationsOpenAt: event.registrationsOpenAt ?? null,
						hostsManageRegistrations: event.hostsManageRegistrations,
						accountRequiredForRegistration: event.accountRequiredForRegistration,
						maxConcurrentSeats: event.maxConcurrentSeats ?? null,
						volunteerApplicationsOpen: open,
						volunteerApplicationsDeadline: event.volunteerApplicationsDeadline ?? null,
						version: event.version
					})
				)
			);
			notifySuccess($_(open ? 'volunteers.applications.opened' : 'volunteers.applications.closed'));
		} catch (error) {
			volunteerErrors.notify(error);
		} finally {
			busy = false;
		}
	}
</script>

<section aria-labelledby="applications-title" data-testid="applications-setting">
	<div>
		<h2 id="applications-title">{$_('volunteers.applications.title')}</h2>
		<p>
			<strong>
				{$_(
					event.volunteerApplicationsOpen
						? 'volunteers.applications.isOpen'
						: 'volunteers.applications.isClosed'
				)}
			</strong>
			{#if event.volunteerApplicationsDeadline}
				{$_('volunteers.applications.until', {
					values: {
						date: formatDateTime(event.volunteerApplicationsDeadline, lang, event.timezone)
					}
				})}
			{/if}
			{$_('volunteers.applications.posts', { values: { count: publicPosts } })}
		</p>
		{#if event.volunteerApplicationsOpen}
			<p class="link">
				<code>{url}</code>
				<CopyButton
					text={url}
					iconDescription={$_('volunteers.applications.copy')}
					feedback={$_('volunteers.applications.copied')}
				/>
			</p>
		{/if}
	</div>
	<div class="actions">
		<ActionButton
			kind={event.volunteerApplicationsOpen ? 'tertiary' : 'primary'}
			size="field"
			loading={busy}
			onclick={() => void toggle()}
			testid="applications-toggle"
		>
			{$_(
				event.volunteerApplicationsOpen
					? 'volunteers.applications.close'
					: 'volunteers.applications.open'
			)}
		</ActionButton>
		<AppLink
			to={`/manage/events/${workspace.id}/settings/openings`}
			class="bx--btn bx--btn--field bx--btn--ghost"
		>
			{$_('volunteers.applications.settings')}
		</AppLink>
	</div>
</section>

<style>
	section {
		display: flex;
		flex-wrap: wrap;
		gap: 1rem;
		align-items: center;
		justify-content: space-between;
		padding: 1rem;
		background: var(--cds-layer-01, #f4f4f4);
	}
	section > div:first-child {
		min-width: 0;
	}
	h2 {
		margin-bottom: 0.25rem;
		font-size: 1.125rem;
		font-weight: 600;
	}
	p {
		max-width: 44rem;
	}
	.link {
		display: flex;
		gap: 0.25rem;
		align-items: center;
		margin-top: 0.25rem;
	}
	code {
		overflow-wrap: anywhere;
		font-size: 0.875rem;
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem;
	}
</style>
