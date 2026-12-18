<script lang="ts">
	/**
	 * Modale d'une action qui demande plus qu'un « oui » : message, options, impact. L'erreur reste
	 * dans la modale, la saisie est conservée. `submit` lève en cas d'échec ; sinon la modale se ferme.
	 */
	import { InlineNotification, Modal } from 'carbon-components-svelte';
	import type { Snippet } from 'svelte';
	import { tick } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { network } from '#lib/offline/network.svelte.ts';
	import { eventErrorText } from './errors.ts';

	let {
		heading,
		submitLabel,
		danger = false,
		disabled = false,
		submit,
		onclose,
		focus = undefined,
		testid = undefined,
		errorDetails = undefined,
		children
	}: {
		heading: string;
		submitLabel: string;
		danger?: boolean;
		disabled?: boolean;
		submit: () => Promise<void>;
		onclose: () => void;
		/** Sélecteur de l'élément qui reçoit le focus à l'ouverture. */
		focus?: string;
		testid?: string;
		/** Précisions sur l'échec (créneaux gênants…), sous le message d'erreur. */
		errorDetails?: Snippet<[unknown]>;
		children: Snippet;
	} = $props();

	let busy = $state(false);
	let error = $state.raw<unknown>();
	let alert = $state<HTMLElement>();

	async function run() {
		if (busy || disabled || !network.online) return;
		busy = true;
		error = undefined;
		try {
			await submit();
			onclose();
		} catch (caught) {
			error = caught;
		} finally {
			busy = false;
		}
		// Le bouton désactivé pendant l'envoi a perdu le focus : il revient dans la modale, sur l'erreur.
		await tick();
		alert?.focus();
	}
</script>

<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
<Modal
	open
	hasForm
	size="sm"
	{danger}
	modalHeading={heading}
	primaryButtonText={submitLabel}
	primaryButtonDisabled={busy || disabled || !network.online}
	secondaryButtonText={$_('ui.confirm.cancel')}
	iconDescription={$_('ui.close')}
	{...focus ? { selectorPrimaryFocus: focus } : {}}
	data-testid={testid}
	on:click:button--secondary={onclose}
	on:close={onclose}
	on:submit={() => void run()}
>
	{#if error !== undefined}
		<div bind:this={alert} role="alert" tabindex="-1" class="failure" data-testid="modal-error">
			<InlineNotification
				kind="error"
				lowContrast
				hideCloseButton
				title={$_('events.modal.failed')}
				subtitle={eventErrorText(error)}
				statusIconDescription={$_('events.icons.error')}
			/>
			{@render errorDetails?.(error)}
		</div>
	{/if}
	{@render children()}
	{#if !network.online}<p>{$_('offline.formDisabled')}</p>{/if}
</Modal>

<style>
	.failure:focus {
		outline: none;
	}
</style>
