<script lang="ts">
	/** CPT-03 : mot de passe oublié. Réponse identique que l'adresse soit connue ou non (SEC-09). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { forgotPassword } from '#lib/api/generated/endpoints/login/login.ts';
	import EmailRequest from '#lib/account/EmailRequest.svelte';
</script>

<EmailRequest
	title={$_('account.forgot.title')}
	text={$_('account.forgot.text')}
	submitLabel={$_('account.forgot.submit')}
	sentText={$_('account.forgot.sentText')}
	send={(email) => api(forgotPassword({ email }))}
/>
