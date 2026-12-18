<script lang="ts">
	/** CPT-01 : recevoir un nouvel e-mail de vérification. Réponse identique que l'adresse soit connue ou non (SEC-09). */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { resendVerification } from '#lib/api/generated/endpoints/login/login.ts';
	import EmailRequest from '#lib/account/EmailRequest.svelte';
</script>

<EmailRequest
	title={$_('account.verification.title')}
	text={$_('account.verification.text')}
	submitLabel={$_('account.verification.submit')}
	sentText={$_('account.verification.sentText')}
	send={(email) => api(resendVerification({ email }))}
/>
