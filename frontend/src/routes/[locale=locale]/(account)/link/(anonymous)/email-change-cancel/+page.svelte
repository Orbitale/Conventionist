<script lang="ts">
	/** Annuler un changement d'adresse que l'on n'a pas demandé (FS CPT-04) : lien envoyé à l'ancienne. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { cancelEmailChange } from '#lib/api/generated/endpoints/login/login.ts';
	import SimpleLinkPage from '#lib/account/SimpleLinkPage.svelte';
	import { loadSession } from '#lib/session/session.svelte.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
</script>

<SimpleLinkPage
	title={$_('account.emailCancel.title')}
	text={$_('account.emailCancel.text')}
	submitLabel={$_('account.emailCancel.submit')}
	doneTitle={$_('account.emailCancel.done')}
	doneText={$_('account.emailCancel.doneText')}
	action={async (token) => {
		await api(cancelEmailChange({ token }));
		await loadSession(true);
	}}
>
	{#snippet next()}
		<LinkButton to="/account/forgot-password">{$_('account.forgot.title')}</LinkButton>
	{/snippet}
</SimpleLinkPage>
