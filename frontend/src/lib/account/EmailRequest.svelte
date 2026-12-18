<script lang="ts">
	/** Demande d'un e-mail à une adresse saisie ; l'écran suivant ne dit jamais si elle est connue. */
	import { _ } from 'svelte-i18n';
	import Panel from '#lib/site/Panel.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';
	import { submitting } from './errors.ts';
	import { isEmail } from './password.ts';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let {
		title,
		text,
		submitLabel,
		sentText,
		send
	}: {
		title: string;
		text: string;
		submitLabel: string;
		sentText: string;
		send: (email: string) => Promise<unknown>;
	} = $props();

	let sent = $state(false);
	const form = createForm({
		initial: { email: '' },
		validate: ({ email }) => ({
			email: isEmail(email) ? undefined : $_('account.violation.email')
		}),
		submit: ({ email }) => submitting(send(email.trim())),
		onSuccess: () => {
			sent = true;
		}
	});
</script>

<Page {title}>
	{#if sent}
		<Panel title={$_('account.emailRequest.sent')} tone="success" focus testid="email-sent">
			<p>{sentText}</p>
		</Panel>
	{:else}
		<p class="text">{text}</p>
		<Form {form} {submitLabel} label={title} guard={false}>
			<TextField
				{form}
				name="email"
				type="email"
				label={$_('session.email')}
				autocomplete="email"
				maxlength={LIMITS.email}
				required
			/>
		</Form>
	{/if}
	<p class="back">
		<AppLink to="/account/login" class="bx--link">{$_('account.emailRequest.back')}</AppLink>
	</p>
</Page>

<style>
	.text {
		max-width: 44rem;
	}
	.back {
		margin-top: 2rem;
	}
</style>
