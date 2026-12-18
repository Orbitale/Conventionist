<script lang="ts">
	/** Confirmer sa nouvelle adresse e-mail (FS CPT-04, CPT-08). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { confirmEmailChange } from '#lib/api/generated/endpoints/login/login.ts';
	import SimpleLinkPage from '#lib/account/SimpleLinkPage.svelte';
	import { loadSession } from '#lib/session/session.svelte.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
</script>

<SimpleLinkPage
	title={$_('account.emailChange.title')}
	text={$_('account.emailChange.text')}
	submitLabel={$_('account.emailChange.submit')}
	doneTitle={$_('account.emailChange.done')}
	doneText={$_('account.emailChange.doneText')}
	action={async (token) => {
		await api(confirmEmailChange({ token }));
		await loadSession(true);
	}}
>
	{#snippet next()}
		<LinkButton to="/account/settings">{$_('account.settings.title')}</LinkButton>
	{/snippet}
	{#snippet recover()}
		<p>{$_('account.emailChange.recover')}</p>
	{/snippet}
</SimpleLinkPage>
