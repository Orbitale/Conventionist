<script lang="ts">
	/** Informations publiques d'un évènement et couverture (FS EVT-04). */
	import { FileUploaderButton } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import ApiImage from '#lib/api/ApiImage.svelte';
	import { uploadEventFile } from '#lib/api/generated/endpoints/common/common.ts';
	import { updateEvent } from '#lib/api/generated/endpoints/event/event.ts';
	import type { EventForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { notifyEventError, submitting } from '#lib/events/errors.ts';
	import EventPage from '#lib/events/EventPage.svelte';
	import ReadOnly from '#lib/events/ReadOnly.svelte';
	import RichTextField from '#lib/events/RichTextField.svelte';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { network } from '#lib/offline/network.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	const workspace = useEvent();
	const values = (event: EventForManagerJsonld) => ({
		name: event.name,
		slug: event.slug,
		description: event.description ?? '',
		contactEmail: event.contactEmail ?? '',
		ticketingUrl: event.ticketingUrl ?? '',
		coverId: event.coverId ?? '',
		version: event.version
	});

	const form = createForm({
		initial: values(workspace.event),
		validate: ({ name, slug }) => ({
			name: name.trim() === '' ? $_('events.form.nameRequired') : undefined,
			slug: /^[a-z0-9]+(-[a-z0-9]+)*$/.test(slug.trim())
				? undefined
				: $_('events.violation.slug_invalid')
		}),
		submit: (input) =>
			submitting(() =>
				api(
					updateEvent(workspace.id, {
						name: input.name.trim(),
						slug: input.slug.trim(),
						description: input.description || null,
						contactEmail: input.contactEmail.trim() || null,
						ticketingUrl: input.ticketingUrl.trim() || null,
						coverId: input.coverId || null,
						version: input.version
					})
				)
			),
		onSuccess: (event) => {
			workspace.set(event);
			form.reset(values(event));
			notifySuccess($_('events.form.saved', { values: { name: event.name } }));
		}
	});

	async function reload() {
		await workspace.reload();
		form.reset(values(workspace.event));
	}

	let uploading = $state(false);
	async function upload(files: readonly File[]) {
		const file = files[0];
		if (!file) return;
		uploading = true;
		try {
			const stored = await api(uploadEventFile(workspace.id, { file }, { purpose: 'event_cover' }));
			form.values.coverId = stored.id;
		} catch (error) {
			notifyEventError(error);
		} finally {
			uploading = false;
		}
	}
</script>

<EventPage title={$_('events.info.title')} section="settings">
	<ReadOnly>
		<Form {form} onreload={reload}>
			<TextField
				{form}
				name="name"
				label={$_('events.form.name')}
				maxlength={LIMITS.name}
				required
			/>
			<TextField
				{form}
				name="slug"
				label={$_('events.form.slug')}
				help={$_('events.form.slugHelp', { values: { slug: form.values.slug } })}
				maxlength={LIMITS.name}
				required
			/>
			{#if workspace.event.status === 'published' && form.values.slug !== workspace.event.slug}
				<p class="warning" role="status">{$_('events.form.slugWarning')}</p>
			{/if}
			<RichTextField
				{form}
				name="description"
				label={$_('events.form.description')}
				help={$_('events.form.descriptionHelp')}
			/>
			<div class="cover" data-testid="event-cover">
				<span class="bx--label">{$_('events.form.cover')}</span>
				{#if form.values.coverId}
					<ApiImage
						src={`/api/files/${encodeURIComponent(form.values.coverId)}`}
						alt={$_('events.form.coverAlt', { values: { name: form.values.name } })}
					/>
				{/if}
				<div class="cover-actions">
					<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
					<FileUploaderButton
						labelText={$_(
							form.values.coverId ? 'events.form.coverReplace' : 'events.form.coverAdd'
						)}
						kind="tertiary"
						size="field"
						accept={['image/jpeg', 'image/png', 'image/webp']}
						disableLabelChanges
						disabled={uploading || !network.online || workspace.readonly}
						on:change={({ detail }) => void upload(detail)}
					/>
					{#if form.values.coverId}
						<ActionButton
							kind="ghost"
							size="field"
							onclick={() => (form.values.coverId = '')}
							testid="cover-remove"
						>
							{$_('events.form.coverRemove')}
						</ActionButton>
					{/if}
				</div>
				<p class="bx--form__helper-text">{$_('events.form.coverHelp')}</p>
			</div>
			<TextField
				{form}
				name="contactEmail"
				type="email"
				label={$_('events.form.contactEmail')}
				help={$_('events.form.contactEmailHelp')}
				maxlength={LIMITS.email}
			/>
			<TextField
				{form}
				name="ticketingUrl"
				type="url"
				label={$_('events.form.ticketingUrl')}
				help={$_('events.form.ticketingUrlHelp')}
				placeholder="https://"
				maxlength={LIMITS.line}
			/>
		</Form>
	</ReadOnly>
</EventPage>

<style>
	.warning {
		padding: 0.75rem 1rem;
		border-left: 3px solid var(--cds-support-warning, #f1c21b);
		background: var(--cds-layer-01, #f4f4f4);
	}
	.cover :global(img) {
		max-width: 100%;
		max-height: 16rem;
		object-fit: contain;
	}
	.cover-actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin-block: 0.5rem 0.25rem;
	}
</style>
