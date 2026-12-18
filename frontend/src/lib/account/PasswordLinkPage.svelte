<script lang="ts">
	/** Page d'un lien reçu par e-mail qui demande de choisir un mot de passe (CPT-03, INST-03). */
	import { _ } from 'svelte-i18n';
	import { loadSession } from '#lib/session/session.svelte.ts';
	import { createLinkPage } from '#lib/site/link.svelte.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import Panel from '#lib/site/Panel.svelte';
	import Page from '#lib/ui/Page.svelte';
	import PasswordForm from './PasswordForm.svelte';

	let {
		title,
		text,
		submitLabel,
		doneTitle,
		doneText,
		save
	}: {
		title: string;
		text: string;
		submitLabel: string;
		doneTitle: string;
		doneText: string;
		save: (token: string, password: string) => Promise<unknown>;
	} = $props();

	const link = createLinkPage<true>();
	let done = $state(false);
</script>

<svelte:head><meta name="referrer" content="no-referrer" /></svelte:head>

<Page {title}>
	{#if done}
		<Panel title={doneTitle} tone="success" focus testid="link-done">
			<p>{doneText}</p>
			<LinkButton to="/account/login" testid="to-login">{$_('session.login.submit')}</LinkButton>
		</Panel>
	{:else if link.token}
		<p class="text">{text}</p>
		<PasswordForm
			label={title}
			{submitLabel}
			save={(password) => save(link.token ?? '', password)}
			onsaved={() => {
				done = true;
				// Les sessions sont révoquées : celle de cet appareil aussi.
				void loadSession(true);
			}}
		/>
	{:else}
		<Panel title={$_('account.link.missing')} tone="error" testid="link-failure">
			<p>{$_('account.link.missingText')}</p>
			<LinkButton to="/account/forgot-password" kind="tertiary">
				{$_('account.forgot.title')}
			</LinkButton>
		</Panel>
	{/if}
</Page>

<style>
	.text {
		max-width: 44rem;
	}
</style>
