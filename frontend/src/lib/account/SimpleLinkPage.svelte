<script lang="ts">
	/**
	 * Page d'un lien reçu par e-mail qui ne demande qu'une confirmation (CPT-01, CPT-04) : rien ne
	 * se passe à l'ouverture (SEC-13), le jeton quitte la barre d'adresse et n'est envoyé qu'au clic.
	 */
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { createLinkPage } from '#lib/site/link.svelte.ts';
	import Panel from '#lib/site/Panel.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import Page from '#lib/ui/Page.svelte';
	import { accountErrorText } from './errors.ts';

	let {
		title,
		text,
		submitLabel,
		doneTitle,
		doneText,
		action,
		next,
		recover = undefined
	}: {
		title: string;
		text: string;
		submitLabel: string;
		doneTitle: string;
		doneText: string;
		action: (token: string) => Promise<unknown>;
		/** Suite proposée une fois l'action faite. */
		next: Snippet;
		/** Comment obtenir un lien valable, si celui-ci ne l'est pas. */
		recover?: Snippet;
	} = $props();

	const link = createLinkPage<true>();
	let failure = $state<string>();
	let done = $state(false);
	let busy = $state(false);

	async function submit() {
		if (!link.token || busy) return;
		busy = true;
		failure = undefined;
		try {
			await action(link.token);
			done = true;
		} catch (error) {
			failure = accountErrorText(error);
		} finally {
			busy = false;
		}
	}
</script>

<svelte:head><meta name="referrer" content="no-referrer" /></svelte:head>

<Page {title}>
	{#if done}
		<Panel title={doneTitle} tone="success" focus testid="link-done">
			<p>{doneText}</p>
			{@render next()}
		</Panel>
	{:else if !link.token}
		<Panel title={$_('account.link.missing')} tone="error" testid="link-failure">
			<p>{$_('account.link.missingText')}</p>
			{@render recover?.()}
		</Panel>
	{:else}
		{#if failure}
			<div role="alert">
				<Panel title={$_('account.link.refused')} tone="error" testid="link-failure">
					<p>{failure}</p>
					{@render recover?.()}
				</Panel>
			</div>
		{/if}
		<p class="text">{text}</p>
		<ActionButton onclick={() => void submit()} loading={busy} testid="link-submit">
			{submitLabel}
		</ActionButton>
	{/if}
</Page>

<style>
	.text {
		max-width: 44rem;
		margin-bottom: 1.5rem;
	}
</style>
