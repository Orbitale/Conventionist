<script lang="ts">
	/** État d'erreur d'une lecture (FS RT-05) : dit quoi faire, et permet de réessayer. */
	import { Button, InlineNotification } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { errorText } from '../feedback.svelte.ts';

	let { error, onretry = undefined }: { error: unknown; onretry?: () => void } = $props();

	// Recalculé au changement de langue comme au changement d'erreur.
	const text = $derived.by(() => {
		void $_;
		return errorText(error);
	});
</script>

<div class="error-state" data-testid="error-state">
	<InlineNotification
		kind="error"
		role="alert"
		lowContrast
		hideCloseButton
		title={$_('ui.states.errorTitle')}
		subtitle={text}
	/>
	{#if onretry}
		<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
		<Button kind="tertiary" size="small" on:click={onretry}>{$_('ui.states.retry')}</Button>
	{/if}
</div>

<style>
	.error-state :global(.bx--inline-notification) {
		max-width: none;
	}
</style>
