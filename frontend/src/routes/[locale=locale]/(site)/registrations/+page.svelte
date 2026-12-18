<script lang="ts">
	/** « Retrouver mes inscriptions » : renvoie les liens de gestion par e-mail (FS INS-07). */
	import { _, locale } from 'svelte-i18n';
	import { api } from '#lib/api/errors.ts';
	import { recoverRegistrationLinks } from '#lib/api/generated/endpoints/registration/registration.ts';
	import { isLocale } from '#lib/i18n/index.ts';
	import DemoLink from '#lib/site/DemoLink.svelte';
	import { submitting } from '#lib/site/errors.ts';
	import Panel from '#lib/site/Panel.svelte';
	import PublicForm from '#lib/site/PublicForm.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let sent = $state<{ email: string; demoLink?: string | null }>();

	const form = createForm({
		initial: { email: '', website: '' },
		validate: (values) => ({
			email: values.email.trim() ? undefined : $_('public.violation.emailRequired')
		}),
		submit: (values) =>
			submitting(
				api(
					recoverRegistrationLinks({
						email: values.email.trim(),
						locale: isLocale($locale ?? '') ? ($locale as 'fr' | 'en') : 'fr',
						website: values.website
					})
				)
			),
		onSuccess: (receipt, values) => {
			sent = { email: values.email.trim(), demoLink: receipt.demoLink };
		}
	});
</script>

<Page title={$_('public.recover.title')}>
	{#if sent}
		<Panel title={$_('public.recover.sent')} tone="success" focus testid="recover-sent">
			<!-- Même réponse que l'adresse soit connue ou non (SEC-04). -->
			<p>{$_('public.recover.sentText', { values: { email: sent.email } })}</p>
			<DemoLink href={sent.demoLink} />
		</Panel>
	{:else}
		<p class="intro">{$_('public.recover.text')}</p>
		<PublicForm
			{form}
			submitLabel={$_('public.recover.submit')}
			purpose={$_('public.recover.purpose')}
			honeypot
		>
			<TextField
				{form}
				name="email"
				type="email"
				label={$_('public.email')}
				autocomplete="email"
				maxlength={LIMITS.email}
				required
			/>
		</PublicForm>
	{/if}
</Page>

<style>
	.intro {
		max-width: 44rem;
		margin-bottom: 1rem;
	}
</style>
