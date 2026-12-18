<script lang="ts" generics="T extends FormValues">
	/**
	 * Formulaire : récapitulatif d'erreurs focalisé (FS A11Y-04), avertissement `stale_object`
	 * (RT-04), désactivation hors ligne avec explication (HL-04), garde de modifications non
	 * enregistrées (P-4). Les champs sont les composants `*Field` de ce dossier.
	 *
	 *     <Form {form} submitLabel={$_('ui.form.save')} onreload={reload}>
	 *       <TextField {form} name="name" label={$_('venues.name')} required />
	 *     </Form>
	 */
	import { InlineNotification } from 'carbon-components-svelte';
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { network } from '#lib/offline/network.svelte.ts';
	import ActionButton from '../ActionButton.svelte';
	import type { FormController, FormValues } from './form.svelte.ts';
	import { holdUnsaved } from './unsaved.ts';
	import UnsavedGuard from './UnsavedGuard.svelte';

	let {
		form,
		children,
		submitLabel = undefined,
		actions = undefined,
		onreload = undefined,
		guard = true,
		id = undefined,
		label = undefined
	}: {
		form: FormController<T>;
		children: Snippet;
		submitLabel?: string;
		/** Boutons secondaires (Annuler…), affichés après le bouton d'envoi. */
		actions?: Snippet;
		/** Recharge l'objet après `stale_object` ; la page relit l'API puis appelle `form.reset()`. */
		onreload?: () => void | Promise<void>;
		/** Demande confirmation avant de quitter la page avec des modifications non enregistrées. */
		guard?: boolean;
		id?: string;
		/** Nom accessible du formulaire, s'il n'est pas le seul de la page. */
		label?: string;
	} = $props();

	let summary = $state<HTMLElement>();

	// Après un envoi refusé, le récapitulatif reçoit le focus : il est lu en entier (A11Y-04).
	$effect(() => {
		if (form.failures > 0) summary?.focus();
	});

	// Même sans garde : une page n'est pas rechargée de force (compte changé) sur une saisie.
	$effect(() => (form.dirty ? holdUnsaved() : undefined));

	function onsubmit(event: SubmitEvent) {
		event.preventDefault();
		void form.submit();
	}

	function focusField(event: MouseEvent, targetId: string | undefined) {
		if (!targetId) return;
		const target = document.getElementById(targetId);
		if (!target) return;
		event.preventDefault();
		target.focus();
	}
</script>

{#if guard}
	<UnsavedGuard dirty={form.dirty && !form.submitting} />
{/if}

<form {id} novalidate aria-label={label} {onsubmit} data-testid="form" data-dirty={form.dirty}>
	{#if form.summary.length > 0}
		<div
			class="summary"
			role="alert"
			tabindex="-1"
			bind:this={summary}
			data-testid="form-error-summary"
		>
			<h2>{$_('ui.form.summaryTitle', { values: { count: form.summary.length } })}</h2>
			<ul>
				{#each form.summary as item (item.field ?? item.message)}
					<li>
						{#if item.targetId}
							<a href={`#${item.targetId}`} onclick={(event) => focusField(event, item.targetId)}>
								{item.label ? `${item.label} : ` : ''}{item.message}
							</a>
						{:else}
							{item.message}
						{/if}
					</li>
				{/each}
			</ul>
		</div>
	{/if}

	{#if form.stale}
		<div data-testid="form-stale">
			<InlineNotification
				kind="warning"
				role="alert"
				lowContrast
				hideCloseButton
				title={$_('ui.form.staleTitle')}
				subtitle={$_('ui.form.staleText')}
			/>
			{#if onreload}
				<ActionButton kind="tertiary" size="small" write={false} onclick={() => void onreload()}>
					{$_('ui.form.reload')}
				</ActionButton>
			{/if}
		</div>
	{/if}

	<div class="fields">
		{@render children()}
	</div>

	<div class="buttons">
		<ActionButton type="submit" loading={form.submitting} testid="form-submit">
			{submitLabel ?? $_('ui.form.save')}
		</ActionButton>
		{@render actions?.()}
	</div>
	{#if !network.online}
		<!-- Explication visible à côté du bouton ; le bouton est aussi relié à celle du bandeau. -->
		<p class="offline-help" data-testid="form-offline-help">
			{$_('offline.formDisabled')}
		</p>
	{/if}
</form>

<style>
	form {
		max-width: 44rem;
	}
	.fields {
		display: flex;
		flex-direction: column;
		gap: 1.5rem;
		margin-block: 1rem 2rem;
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
	.summary {
		margin-bottom: 1rem;
		padding: 1rem;
		border-left: 3px solid var(--cds-support-error, #da1e28);
		background: var(--cds-notification-background-error, #fff1f1);
		color: var(--cds-text-primary, #161616);
	}
	.summary:focus {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: 2px;
	}
	.summary h2 {
		margin: 0 0 0.5rem;
		font-size: 1rem;
		font-weight: 600;
	}
	.summary ul {
		margin: 0 0 0 1.25rem;
		list-style: disc;
	}
	.summary a {
		/* Cible d'au moins 24 px de haut (WCAG 2.5.8). */
		display: inline-block;
		min-height: 1.5rem;
		padding-block: 0.125rem;
		color: var(--cds-link-primary, #0f62fe);
		text-decoration: underline;
	}
	.offline-help {
		margin-top: 0.75rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
</style>
