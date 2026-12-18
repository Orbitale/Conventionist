<script lang="ts">
	/** Ne plus recevoir d'e-mail de cette instance (FS NOTIF, lien au bas de chaque message). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { blockEmails } from '#lib/api/generated/endpoints/login/login.ts';
	import { publicErrorText } from '#lib/site/errors.ts';
	import { createLinkPage } from '#lib/site/link.svelte.ts';
	import Panel from '#lib/site/Panel.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import Page from '#lib/ui/Page.svelte';

	const link = createLinkPage<true>();
	let busy = $state(false);
	let done = $state(false);
	let failure = $state<string>();

	async function submit() {
		if (!link.token) return;
		busy = true;
		failure = undefined;
		try {
			await api(blockEmails({ token: link.token }));
			done = true;
		} catch (error) {
			failure = publicErrorText(error);
		} finally {
			busy = false;
		}
	}
</script>

<Page title={$_('public.unsubscribe.title')}>
	{#if !link.token}
		<Panel title={$_('public.link.missing')} tone="error" testid="link-failure">
			<p>{$_('public.link.missingText')}</p>
		</Panel>
	{:else if done}
		<Panel title={$_('public.unsubscribe.done')} tone="success" focus testid="unsubscribed">
			<p>{$_('public.unsubscribe.doneText')}</p>
		</Panel>
	{:else}
		<p>{$_('public.unsubscribe.text')}</p>
		{#if failure}
			<Panel title={$_('public.link.actionFailed')} tone="error" focus testid="link-action-error">
				<p>{failure}</p>
			</Panel>
		{/if}
		<ActionButton loading={busy} onclick={() => void submit()} testid="unsubscribe">
			{$_('public.unsubscribe.submit')}
		</ActionButton>
	{/if}
</Page>

<style>
	p {
		max-width: 44rem;
		margin-bottom: 1rem;
	}
</style>
