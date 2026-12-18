<script lang="ts">
	/** Changer d'adresse e-mail (FS CPT-04) : effectif après vérification de la nouvelle adresse. */
	import { _ } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { changeMyEmail } from '#lib/api/generated/endpoints/me/me.ts';
	import { withReauthentication } from '#lib/session/reauth.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import { submitting } from './errors.ts';
	import Notice from './Notice.svelte';
	import { isEmail } from './password.ts';
	import Section from './Section.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let { email }: { email: string } = $props();
	let sentTo = $state<string>();

	const form = createForm({
		initial: { email: '' },
		validate: (values) => ({
			email: isEmail(values.email) ? undefined : $_('account.violation.email')
		}),
		submit: (values) =>
			submitting(withReauthentication(() => api(changeMyEmail({ email: values.email.trim() })))),
		onSuccess: (_result, values) => {
			sentTo = values.email.trim();
			form.reset({ email: '' });
		}
	});
</script>

<Section
	title={$_('account.email.title')}
	intro={$_('account.email.current', { values: { email } })}
	testid="email-panel"
>
	{#if sentTo}
		<div role="status">
			<Notice title={$_('account.email.sent')} tone="success" testid="email-change-sent">
				<p>{$_('account.email.sentText', { values: { email: sentTo } })}</p>
			</Notice>
		</div>
	{/if}
	<Form
		{form}
		label={$_('account.email.title')}
		submitLabel={$_('account.email.submit')}
		guard={false}
	>
		<TextField
			{form}
			name="email"
			type="email"
			label={$_('account.email.new')}
			help={$_('account.email.help')}
			autocomplete="email"
			maxlength={LIMITS.email}
			required
		/>
	</Form>
</Section>
