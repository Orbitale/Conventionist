<script lang="ts">
	import Modal from '#lib/components/Modal.svelte';
	import CheckboxField from '#lib/components/fields/CheckboxField.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { FormState } from '#lib/forms.svelte.ts';
	import { t } from '#lib/i18n/index.ts';
	import { removeInstance } from '#lib/instances.svelte.ts';
	import type { Instance } from '#lib/types.ts';

	interface Props {
		instance: Instance;
		onRemoved: (instance: Instance) => void;
		onClose: () => void;
	}

	let { instance, onRemoved, onClose }: Props = $props();

	const form = new FormState();
	// docs/INSTANCES.md §2: the database of a local instance is only deleted on request.
	let deleteData = $state(false);

	async function remove() {
		const done = await form.submit(async () => {
			await removeInstance(instance.id, instance.kind === 'local' && deleteData);
			return true;
		});
		if (done) {
			onRemoved(instance);
		}
	}
</script>

<Modal labelledby="instance-remove-title" describedby="instance-remove-message" {onClose}>
	<div class="modal-header">
		<h2 class="modal-title fs-5" id="instance-remove-title">
			{$t('app_instances.remove_title', { name: instance.name })}
		</h2>
		<button type="button" class="btn-close" aria-label={$t('common.close')} onclick={onClose}
		></button>
	</div>
	<div class="modal-body">
		{#if form.error}
			<div class="alert alert-danger" role="alert">{errorMessage(form.error, $t)}</div>
		{/if}
		<p id="instance-remove-message">{$t('app_instances.remove_message')}</p>
		{#if instance.kind === 'local'}
			<CheckboxField
				id="instance-delete-data"
				label={$t('app_instances.delete_data')}
				bind:checked={deleteData}
			/>
		{:else}
			<p class="text-body-secondary small mb-0">{$t('app_instances.delete_data_remote')}</p>
		{/if}
	</div>
	<div class="modal-footer">
		<!-- Q-20: the destructive action is not the default one. -->
		<button type="button" class="btn btn-outline-secondary" data-autofocus onclick={onClose}>
			{$t('common.cancel')}
		</button>
		<button type="button" class="btn btn-danger" disabled={form.submitting} onclick={remove}>
			{#if form.submitting}
				<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
			{:else}
				<i class="fas fa-trash" aria-hidden="true"></i>
			{/if}
			{$t('common.delete')}
		</button>
	</div>
</Modal>
