<script lang="ts">
	/**
	 * Modale d'une décision du bénévolat ou des badges : l'erreur reste dans la modale, la saisie est
	 * conservée. `submit` lève en cas d'échec ; sinon la modale se ferme. `retry` propose de forcer un
	 * refus qui peut l'être (hors disponibilités, confirmation demandée).
	 */
	import { InlineNotification, Modal } from 'carbon-components-svelte';
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { network } from '#lib/offline/network.svelte.ts';
	import { volunteerErrors } from './errors.ts';

	let {
		heading,
		submitLabel,
		danger = false,
		disabled = false,
		submit,
		onclose,
		errorText = volunteerErrors.text,
		retry = undefined,
		focus = undefined,
		testid = undefined,
		children
	}: {
		heading: string;
		submitLabel: string;
		danger?: boolean;
		disabled?: boolean;
		/** `force` : vrai si la personne a confirmé un refus forçable. */
		submit: (force: boolean) => Promise<void>;
		onclose: () => void;
		errorText?: (error: unknown) => string;
		/** Libellé du bouton d'un envoi forcé, ou `undefined` si ce refus ne se force pas. */
		retry?: (error: unknown) => string | undefined;
		/** Sélecteur de l'élément qui reçoit le focus à l'ouverture. */
		focus?: string;
		testid?: string;
		children?: Snippet;
	} = $props();

	let busy = $state(false);
	let error = $state.raw<unknown>();
	const forceLabel = $derived(error === undefined ? undefined : retry?.(error));

	async function run() {
		if (busy || disabled || !network.online) return;
		busy = true;
		const force = forceLabel !== undefined;
		error = undefined;
		try {
			await submit(force);
			onclose();
		} catch (caught) {
			error = caught;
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
	{danger}
	modalHeading={heading}
	primaryButtonText={forceLabel ?? submitLabel}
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
		<div role="alert" data-testid="modal-error">
			<InlineNotification
				kind={forceLabel ? 'warning' : 'error'}
				lowContrast
				hideCloseButton
				title={forceLabel ? $_('volunteers.modal.confirm') : $_('volunteers.modal.failed')}
				subtitle={errorText(error)}
				statusIconDescription=""
			/>
		</div>
	{/if}
	<div class="body">{@render children?.()}</div>
	{#if !network.online}<p>{$_('offline.formDisabled')}</p>{/if}
</Modal>

<style>
	.body {
		display: flex;
		flex-direction: column;
		gap: 1.25rem;
	}
</style>
