<script lang="ts">
	/**
	 * Création ou réglages d'un plan (FS PLAN-02, PLAN-13) : nom, image d'arrière-plan, emplacement
	 * « sujet ». L'image est envoyée en deux temps : `uploadVenueFile` rend un identifiant, que
	 * `createMap` / `updateMap` référence ensuite.
	 */
	import {
		InlineNotification,
		Modal,
		Select,
		SelectItem,
		TextInput
	} from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api, ValidationError } from '#lib/api/errors.ts';
	import { uploadVenueFile } from '#lib/api/generated/endpoints/common/common.ts';
	import { createMap, updateMap } from '#lib/api/generated/endpoints/venue/venue.ts';
	import type { LocationNodeJsonld, MapForManagerJsonld } from '#lib/api/generated/model/index.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import { violationMessage } from '#lib/ui/form/form.svelte.ts';
	import { notifySuccess, notifyWarning } from '#lib/ui/feedback.svelte.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import { fullName } from '#lib/venues/tree.ts';
	import { mapErrorText } from './errors.ts';
	import { aspectRatioChanged } from './geometry.ts';

	let {
		venueId,
		locations,
		map = undefined,
		onclose,
		onsaved
	}: {
		venueId: string;
		locations: LocationNodeJsonld[];
		/** Plan à modifier ; absent : création. */
		map?: MapForManagerJsonld;
		onclose: () => void;
		onsaved: (saved: MapForManagerJsonld) => void | Promise<void>;
	} = $props();

	const uid = $props.id();
	const ACCEPT = 'image/png,image/jpeg,image/webp';

	// svelte-ignore state_referenced_locally
	let name = $state(map?.name ?? '');
	// svelte-ignore state_referenced_locally
	let subjectLocationId = $state(map?.subjectLocationId ?? '');
	let file = $state<File>();
	let errors = $state<Record<string, string>>({});
	let failure = $state<string>();
	let busy = $state(false);

	function onfile(event: Event) {
		file = (event.currentTarget as HTMLInputElement).files?.[0];
		errors = { ...errors, file: '' };
	}

	async function submit() {
		if (busy) return;
		failure = undefined;
		const next: Record<string, string> = {};
		if (name.trim() === '') next.name = $_('maps.form.nameRequired');
		if (!map && !file) next.file = $_('maps.form.fileRequired');
		if (file && !ACCEPT.split(',').includes(file.type)) next.file = $_('maps.form.fileType');
		errors = next;
		if (Object.keys(next).length > 0) return;

		busy = true;
		try {
			let imageId = map?.imageId ?? '';
			if (file) {
				const stored = await api(uploadVenueFile(venueId, { file }));
				imageId = stored.id;
				if (
					map &&
					aspectRatioChanged(
						{ width: map.imageWidth, height: map.imageHeight },
						{ width: stored.width, height: stored.height }
					)
				) {
					notifyWarning($_('maps.form.ratioChanged'));
				}
			}
			const body = { name: name.trim(), imageId, subjectLocationId: subjectLocationId || null };
			const saved = map
				? await api(updateMap(map.id, { ...body, version: map.version }))
				: await api(createMap(venueId, body));
			notifySuccess(
				$_(map ? 'maps.form.saved' : 'maps.form.created', { values: { name: saved.name } })
			);
			await onsaved(saved);
			onclose();
		} catch (error) {
			if (error instanceof ValidationError && error.violations.length > 0) {
				const found: Record<string, string> = {};
				for (const violation of error.violations) {
					const field = violation.propertyPath === 'imageId' ? 'file' : violation.propertyPath;
					found[field in { name: 1, file: 1 } ? field : 'general'] = violationMessage(violation);
				}
				errors = found;
				failure = found.general;
			} else {
				failure = mapErrorText(error);
			}
		} finally {
			busy = false;
		}
	}
</script>

<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
<Modal
	open
	hasForm
	size="sm"
	modalHeading={map ? $_('maps.form.editTitle') : $_('maps.form.createTitle')}
	primaryButtonText={map ? $_('ui.form.save') : $_('maps.form.create')}
	primaryButtonDisabled={busy || !network.online}
	secondaryButtonText={$_('ui.confirm.cancel')}
	iconDescription={$_('ui.close')}
	selectorPrimaryFocus="#{uid}-name"
	preventCloseOnClickOutside
	data-testid="map-form"
	on:click:button--secondary={onclose}
	on:close={onclose}
	on:submit={() => void submit()}
>
	{#if failure}
		<InlineNotification
			kind="error"
			lowContrast
			hideCloseButton
			title={failure}
			statusIconDescription={$_('maps.editor.error')}
		/>
	{/if}
	<div class="fields">
		<TextInput
			id="{uid}-name"
			name="name"
			labelText={$_('maps.form.name')}
			maxlength={LIMITS.name}
			required
			invalid={Boolean(errors.name)}
			invalidText={errors.name ?? ''}
			aria-describedby={errors.name ? `error-${uid}-name` : undefined}
			bind:value={name}
		/>
		<div class="file">
			<label class="bx--label" for="{uid}-file">
				{map ? $_('maps.form.replaceImage') : $_('maps.form.image')}
			</label>
			<input
				id="{uid}-file"
				name="file"
				type="file"
				accept={ACCEPT}
				aria-describedby="{uid}-file-help {errors.file ? `${uid}-file-error` : ''}"
				aria-invalid={errors.file ? 'true' : undefined}
				onchange={onfile}
				data-testid="map-form-file"
			/>
			<p id="{uid}-file-help" class="bx--form__helper-text">
				{map ? $_('maps.form.replaceHelp') : $_('maps.form.imageHelp')}
			</p>
			{#if errors.file}
				<p id="{uid}-file-error" class="bx--form-requirement error" role="alert">{errors.file}</p>
			{/if}
		</div>
		<Select
			id="{uid}-subject"
			labelText={$_('maps.form.subject')}
			helperText={$_('maps.form.subjectHelp')}
			bind:selected={subjectLocationId}
		>
			<SelectItem value="" text={$_('maps.form.subjectNone')} />
			{#each locations.filter((location) => location.type !== 'booth') as location (location.id)}
				<SelectItem value={location.id} text={fullName(locations, location)} />
			{/each}
		</Select>
	</div>
</Modal>

<style>
	.fields {
		display: grid;
		gap: 1.25rem;
	}
	.file input {
		display: block;
		max-width: 100%;
		color: var(--cds-text-primary, #161616);
	}
	.error {
		display: block;
		max-height: none;
		color: var(--cds-text-error, #da1e28);
	}
</style>
