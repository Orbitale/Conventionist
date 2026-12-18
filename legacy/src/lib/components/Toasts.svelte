<script lang="ts">
	import { dismissToast, toasts } from '#lib/toast.svelte.ts';
	import { t } from '#lib/i18n/index.ts';

	// F-23: two live regions that always exist (a live region added together with its content is
	// often not announced): errors in the assertive `alert`, the rest in the polite `status`.
	let errors = $derived(toasts.filter((item) => item.level === 'danger'));
	let others = $derived(toasts.filter((item) => item.level !== 'danger'));
</script>

{#snippet list(items: typeof toasts)}
	{#each items as item (item.id)}
		<div class="toast show align-items-center text-bg-{item.level} border-0 mb-2">
			<div class="d-flex">
				<div class="toast-body text-pre-line">{item.message}</div>
				<button
					type="button"
					class="btn-close btn-close-white me-2 m-auto"
					aria-label={$t('common.close')}
					onclick={() => dismissToast(item.id)}
				></button>
			</div>
		</div>
	{/each}
{/snippet}

<div class="toast-container position-fixed bottom-0 end-0 p-3">
	<div role="alert" aria-live="assertive" aria-atomic="false">{@render list(errors)}</div>
	<div role="status" aria-live="polite" aria-atomic="false">{@render list(others)}</div>
</div>
