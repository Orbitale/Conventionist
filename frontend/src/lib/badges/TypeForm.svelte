<script lang="ts">
	/** Liste de badges : nom, mention imprimée, couleur, format, logo, avec l'aspect du badge. */
	import { FileUploaderButton } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { createBadgeType, updateBadgeType } from '#lib/api/generated/endpoints/badge/badge.ts';
	import { uploadEventFile } from '#lib/api/generated/endpoints/common/common.ts';
	import type { BadgeTypeForManagerBadgeTypeInputFormat } from '#lib/api/generated/model/index.ts';
	import { useEvent } from '#lib/events/workspace.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import SelectField from '#lib/ui/form/SelectField.svelte';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';
	import ColorField from '#lib/volunteers/ColorField.svelte';
	import BadgeFace from './BadgeFace.svelte';
	import { badgeErrors } from './errors.ts';
	import type { BadgeType } from './types.ts';

	const PRESETS = ['staff', 'security', 'info', 'press', 'guest'] as const;
	const COLORS = {
		staff: '#0f62fe',
		security: '#da1e28',
		info: '#198038',
		press: '#8a3ffc',
		guest: '#f1c21b'
	};

	let {
		type = undefined,
		onsaved,
		onreload = undefined
	}: {
		type?: BadgeType;
		onsaved: (type: BadgeType) => void | Promise<void>;
		onreload?: () => void | Promise<void>;
	} = $props();

	const workspace = useEvent();
	// svelte-ignore state_referenced_locally (valeurs de départ du formulaire)
	const form = createForm({
		initial: {
			name: type?.name ?? '',
			printedLabel: type?.printedLabel ?? '',
			color: type?.color ?? '#0f62fe',
			format: (type?.format ?? 'card_86x54') as BadgeTypeForManagerBadgeTypeInputFormat,
			logoId: type?.logoId ?? ''
		},
		validate: ({ name, printedLabel }) => ({
			name: name.trim() ? undefined : $_('badges.violation.name_blank'),
			printedLabel: printedLabel.trim() ? undefined : $_('badges.violation.label_blank')
		}),
		submit: (values) =>
			badgeErrors.submitting(async () => {
				const input = {
					...values,
					name: values.name.trim(),
					printedLabel: values.printedLabel.trim(),
					logoId: values.logoId || null
				};
				return type
					? await api(updateBadgeType(type.id, { ...input, version: type.version }))
					: await api(createBadgeType(workspace.id, input));
			}),
		onSuccess: (saved) => {
			form.reset($state.snapshot(form.values));
			return onsaved(saved);
		}
	});

	let uploading = $state(false);
	let logoError = $state('');

	async function upload(files: readonly File[]) {
		const file = files[0];
		if (!file) return;
		uploading = true;
		logoError = '';
		try {
			const stored = await api(uploadEventFile(workspace.id, { file }, { purpose: 'badge_logo' }));
			form.values.logoId = stored.id;
		} catch (error) {
			logoError = badgeErrors.text(error);
		} finally {
			uploading = false;
		}
	}
	function preset(name: (typeof PRESETS)[number]) {
		form.values.name = $_(`badges.presets.${name}.name`);
		form.values.printedLabel = $_(`badges.presets.${name}.label`);
		form.values.color = COLORS[name];
	}
</script>

<div class="layout">
	<div>
		{#if !type}
			<div class="presets" role="group" aria-label={$_('badges.presets.title')}>
				<span>{$_('badges.presets.title')}</span>
				{#each PRESETS as name (name)}
					<ActionButton kind="tertiary" size="small" write={false} onclick={() => preset(name)}>
						{$_(`badges.presets.${name}.name`)}
					</ActionButton>
				{/each}
			</div>
		{/if}
		<Form
			{form}
			label={type ? $_('badges.type.edit') : $_('badges.type.new')}
			submitLabel={type ? $_('ui.form.save') : $_('badges.type.create')}
			{...onreload ? { onreload } : {}}
		>
			<TextField
				{form}
				name="name"
				label={$_('badges.type.name')}
				help={$_('badges.type.nameHelp')}
				maxlength={LIMITS.name}
				required
			/>
			<TextField
				{form}
				name="printedLabel"
				label={$_('badges.type.label')}
				help={$_('badges.type.labelHelp')}
				maxlength={LIMITS.badgeLabel}
				required
			/>
			<ColorField {form} label={$_('badges.type.color')} />
			<SelectField
				{form}
				name="format"
				label={$_('badges.type.format')}
				options={(['card_86x54', 'a6'] as const).map((value) => ({
					value,
					label: $_(`badges.format.${value}`)
				}))}
			/>
			<div class="logo" role="group" aria-label={$_('badges.type.logo')}>
				<span class="bx--label">{$_('badges.type.logo')}</span>
				<p>{$_('badges.type.logoHelp')}</p>
				<div>
					<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
					<FileUploaderButton
						kind="tertiary"
						size="field"
						accept={['image/png', 'image/jpeg', 'image/webp']}
						disabled={uploading}
						disableLabelChanges
						labelText={$_(form.values.logoId ? 'badges.type.logoReplace' : 'badges.type.logoAdd')}
						on:change={({ detail }) => void upload(detail)}
					/>
					{#if form.values.logoId}
						<ActionButton
							kind="ghost"
							size="field"
							write={false}
							onclick={() => (form.values.logoId = '')}
						>
							{$_('badges.type.logoRemove')}
						</ActionButton>
					{/if}
				</div>
				<p role="alert" class="error">{logoError}</p>
			</div>
		</Form>
	</div>
	<div class="aspect">
		<p>{$_('badges.type.aspect')}</p>
		<BadgeFace
			label={form.values.printedLabel || $_('badges.type.label')}
			color={form.values.color}
			format={form.values.format}
			logoId={form.values.logoId}
			name={$_('badges.type.sampleName')}
		/>
	</div>
</div>

<style>
	.layout {
		display: grid;
		grid-template-columns: minmax(0, 1fr) auto;
		gap: 2rem 3rem;
	}
	.presets {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		align-items: center;
		margin-bottom: 1.5rem;
	}
	.presets span {
		font-size: 0.875rem;
	}
	.aspect {
		position: sticky;
		top: 4rem;
		align-self: start;
	}
	.aspect p,
	.logo p {
		margin-bottom: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.logo > div {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
	.logo .error {
		margin-top: 0.5rem;
		color: var(--cds-text-error, #da1e28);
	}
	.error:empty {
		display: none;
	}
	@media (max-width: 65.98rem) {
		.layout {
			grid-template-columns: minmax(0, 1fr);
		}
		.aspect {
			position: static;
			order: -1;
		}
	}
</style>
