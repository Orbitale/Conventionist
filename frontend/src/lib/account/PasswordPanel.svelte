<script lang="ts">
	/** Changer de mot de passe (FS CPT-04) : les autres appareils sont déconnectés. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { changeMyPassword } from '#lib/api/generated/endpoints/me/me.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import PasswordForm from './PasswordForm.svelte';
	import Section from './Section.svelte';
</script>

<Section
	title={$_('account.password.title')}
	intro={$_('account.password.text')}
	testid="password-panel"
>
	<PasswordForm
		label={$_('account.password.title')}
		submitLabel={$_('account.password.submit')}
		save={(password) => withReauthentication(() => api(changeMyPassword({ password })))}
		onsaved={() => notifySuccess($_('account.password.saved'))}
	/>
</Section>
