<script lang="ts">
	import { untrack } from 'svelte';
	import Modal from '#lib/components/Modal.svelte';
	import SelectField from '#lib/components/fields/SelectField.svelte';
	import TextField from '#lib/components/fields/TextField.svelte';
	import { globalMessages } from '#lib/components/auth/violations.ts';
	import { FormState } from '#lib/forms.svelte.ts';
	import { t } from '#lib/i18n/index.ts';
	import { addInstance, updateInstance } from '#lib/instances.svelte.ts';
	import type { Instance, InstanceKind } from '#lib/types.ts';

	interface Props {
		/** Instance to edit; `null` to add one. */
		instance: Instance | null;
		onSaved: (instance: Instance) => void;
		onClose: () => void;
	}

	let { instance, onSaved, onClose }: Props = $props();

	const form = new FormState();
	let name = $state(untrack(() => instance?.name ?? ''));
	let kind: InstanceKind = $state(untrack(() => instance?.kind ?? 'remote'));
	let url = $state(untrack(() => instance?.url ?? ''));

	let kindOptions = $derived(
		(['local', 'remote'] as const).map((value) => ({
			value,
			label: $t(`app_instances.kind.${value}`)
		}))
	);
	let title = $derived(
		instance
			? $t('app_instances.edit_title', { name: instance.name })
			: $t('app_instances.add_title')
	);
	// Errors the fields do not show (not a validation error, or a violation of another field).
	let otherMessages = $derived(globalMessages(form.error, $t, ['name', 'kind', 'url']));

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		const payload = { name, kind, url: kind === 'remote' ? url : null };
		const saved = await form.submit(() =>
			instance ? updateInstance(instance.id, payload) : addInstance(payload)
		);
		if (saved) {
			onSaved(saved);
		}
	}
</script>

<Modal labelledby="instance-form-title" {onClose}>
	<form novalidate onsubmit={submit}>
		<div class="modal-header">
			<h2 class="modal-title fs-5" id="instance-form-title">{title}</h2>
			<button type="button" class="btn-close" aria-label={$t('common.close')} onclick={onClose}
			></button>
		</div>
		<div class="modal-body">
			{#each otherMessages as message, index (index)}
				<div class="alert alert-danger" role="alert">{message}</div>
			{/each}
			<TextField
				id="instance-name"
				label={$t('app_instances.fields.name')}
				bind:value={name}
				required
				maxlength={100}
				errors={form.errors('name')}
			/>
			<SelectField
				id="instance-kind"
				label={$t('app_instances.fields.kind')}
				bind:value={kind}
				options={kindOptions}
				required
				disabled={instance !== null}
				help={instance ? $t('app_instances.fields.kind_locked') : undefined}
				errors={form.errors('kind')}
			/>
			{#if kind === 'remote'}
				<TextField
					id="instance-url"
					type="url"
					label={$t('app_instances.fields.url')}
					bind:value={url}
					required
					maxlength={2048}
					help={$t('app_instances.fields.url_help')}
					errors={form.errors('url')}
				/>
			{/if}
		</div>
		<div class="modal-footer">
			<button type="button" class="btn btn-outline-secondary" onclick={onClose}>
				{$t('common.cancel')}
			</button>
			<button type="submit" class="btn btn-primary" disabled={form.submitting}>
				{#if form.submitting}
					<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
				{:else}
					<i class="fas fa-check" aria-hidden="true"></i>
				{/if}
				{$t('common.save')}
			</button>
		</div>
	</form>
</Modal>
