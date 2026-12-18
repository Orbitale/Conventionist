<script lang="ts">
	/**
	 * Affichage des notifications (région live, FS A11Y-06) et de la confirmation, pour le site
	 * public et « Mon espace ». Dans l'organisation, ce rôle est tenu par SvelteAdmin
	 * (`ManageLayout`). À monter une seule fois par mise en page.
	 */
	import { Modal, ToastNotification } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { answerConfirm, dismissNotice, feedback } from './feedback.svelte.ts';

	const request = $derived(feedback.confirmRequest);
</script>

<div class="notices" aria-live="polite" data-testid="notifications">
	{#each feedback.notices as notice (notice.id)}
		<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
		<ToastNotification
			kind={notice.kind}
			role={notice.kind === 'error' ? 'alert' : 'status'}
			title={notice.title}
			subtitle={notice.subtitle ?? ''}
			lowContrast
			closeButtonDescription={$_('ui.close')}
			on:close={() => dismissNotice(notice.id)}
		/>
	{/each}
</div>

{#if request}
	<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
	<Modal
		open
		danger={request.danger ?? false}
		modalHeading={request.title}
		primaryButtonText={request.confirmLabel ?? $_('ui.confirm.confirm')}
		secondaryButtonText={request.cancelLabel ?? $_('ui.confirm.cancel')}
		iconDescription={$_('ui.close')}
		selectorPrimaryFocus=".bx--btn--secondary"
		on:click:button--secondary={() => answerConfirm(request.id, false)}
		on:submit={() => answerConfirm(request.id, true)}
		on:close={() => answerConfirm(request.id, false)}
	>
		<p>{request.message}</p>
	</Modal>
{/if}

<style>
	.notices {
		position: fixed;
		top: 3.5rem;
		right: 1rem;
		z-index: 9000;
		display: flex;
		flex-direction: column;
		gap: 0.5rem;
		max-width: calc(100vw - 2rem);
	}
</style>
