<script lang="ts" generics="T extends FormValues">
	/**
	 * Formulaire public : cibles d'au moins 44 px (A11Y-06), piège à robots, finalité des données et
	 * lien vers la politique de confidentialité (RT-07).
	 */
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import type { FormController, FormValues } from '#lib/ui/form/form.svelte.ts';

	let {
		form,
		children,
		submitLabel,
		purpose = undefined,
		label = undefined,
		honeypot = false,
		guard = true,
		onreload = undefined,
		actions = undefined
	}: {
		form: FormController<T>;
		children: Snippet;
		submitLabel: string;
		/** À quoi servent les données demandées. */
		purpose?: string;
		label?: string;
		/** Le formulaire a un champ `website` que seuls les robots remplissent (SEC-14). */
		honeypot?: boolean;
		guard?: boolean;
		/** Voir `Form` : rechargement après un conflit de version. */
		onreload?: () => void | Promise<void>;
		/** Boutons secondaires (Annuler…). */
		actions?: Snippet;
	} = $props();
</script>

<div class="public-form">
	<Form {form} {submitLabel} {label} {guard} {onreload} {actions}>
		{@render children()}
		{#if honeypot}
			<div class="trap" aria-hidden="true">
				<label>
					Website
					<input
						type="text"
						name="website"
						tabindex="-1"
						autocomplete="off"
						bind:value={
							() => String(form.values.website ?? ''),
							(value) => ((form.values as FormValues).website = value)
						}
					/>
				</label>
			</div>
		{/if}
		{#if purpose}
			<p class="purpose" data-testid="form-purpose">
				{purpose}
				<AppLink to="/privacy" class="bx--link">{$_('public.privacyLink')}</AppLink>
			</p>
		{/if}
	</Form>
</div>

<style>
	.public-form {
		max-width: 40rem;
	}
	.public-form :global(.bx--text-input),
	.public-form :global(.bx--select-input),
	.public-form :global(.bx--number input[type='number']) {
		height: 2.75rem;
		font-size: 1rem;
	}
	.public-form :global(.bx--text-area) {
		font-size: 1rem;
	}
	.public-form :global(.bx--btn) {
		min-height: 2.75rem;
	}
	.public-form :global(.bx--checkbox-wrapper) {
		margin: 0;
	}
	.public-form :global(.bx--checkbox-label) {
		min-height: 2.75rem;
		padding-block: 0.75rem;
		font-size: 1rem;
		line-height: 1.25rem;
	}
	.public-form :global(.bx--checkbox-label-text) {
		padding-top: 0;
	}
	.public-form :global(.bx--checkbox-label)::before {
		top: 0.8125rem;
	}
	.public-form :global(.bx--checkbox-label)::after {
		top: 1.125rem;
	}
	.public-form :global(.summary li) {
		line-height: 1.5;
	}
	.trap {
		position: absolute;
		width: 1px;
		height: 1px;
		overflow: hidden;
		clip-path: inset(50%);
	}
	.purpose {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.purpose :global(a) {
		font-size: inherit;
	}
</style>
