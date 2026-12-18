<script lang="ts">
	/** Choisir un nouveau mot de passe (FS CPT-03) : toutes les sessions sont révoquées. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { resetPassword } from '#lib/api/generated/endpoints/login/login.ts';
	import PasswordLinkPage from '#lib/account/PasswordLinkPage.svelte';
</script>

<PasswordLinkPage
	title={$_('account.reset.title')}
	text={$_('account.reset.text')}
	submitLabel={$_('account.reset.submit')}
	doneTitle={$_('account.reset.done')}
	doneText={$_('account.reset.doneText')}
	save={(token, password) => api(resetPassword({ token, password }))}
/>
