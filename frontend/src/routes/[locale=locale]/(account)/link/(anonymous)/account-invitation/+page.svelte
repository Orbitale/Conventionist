<script lang="ts">
	/** Activer un compte créé par une personne super-administratrice (FS INST-03). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { acceptAccountInvitation } from '#lib/api/generated/endpoints/login/login.ts';
	import PasswordLinkPage from '#lib/account/PasswordLinkPage.svelte';
</script>

<PasswordLinkPage
	title={$_('account.accountInvitation.title')}
	text={$_('account.accountInvitation.text')}
	submitLabel={$_('account.accountInvitation.submit')}
	doneTitle={$_('account.accountInvitation.done')}
	doneText={$_('account.accountInvitation.doneText')}
	save={(token, password) => api(acceptAccountInvitation({ token, password }))}
/>
