<script lang="ts">
	import { confirmState, _respond } from '#lib/confirm.svelte.ts';
	import { t } from '#lib/i18n/index.ts';
	import Modal from './Modal.svelte';

	let danger = $derived(confirmState.variant === 'danger');
</script>

{#if confirmState.isOpen}
	<Modal labelledby="confirm-title" describedby="confirm-message" onClose={() => _respond(false)}>
		<div class="modal-header">
			<h2 class="modal-title fs-5" id="confirm-title">{$t('confirm.title')}</h2>
		</div>
		<div class="modal-body" id="confirm-message">
			<p class="mb-0">{confirmState.message}</p>
			{#if confirmState.details.length > 0}
				<ul class="mt-2 mb-0">
					{#each confirmState.details as detail, index (index)}
						<li>{detail}</li>
					{/each}
				</ul>
			{/if}
		</div>
		<div class="modal-footer">
			<!-- Q-20: destructive confirmations focus Cancel, so that Enter does not confirm. -->
			<button
				type="button"
				class="btn btn-secondary fw-semibold"
				data-autofocus={danger ? true : undefined}
				onclick={() => _respond(false)}
			>
				{$t('confirm.cancel')}
			</button>
			<button
				type="button"
				class="btn fw-semibold"
				class:btn-danger={danger}
				class:btn-primary={!danger}
				data-autofocus={danger ? undefined : true}
				onclick={() => _respond(true)}
			>
				{confirmState.confirmLabel ?? $t('confirm.ok')}
			</button>
		</div>
	</Modal>
{/if}
