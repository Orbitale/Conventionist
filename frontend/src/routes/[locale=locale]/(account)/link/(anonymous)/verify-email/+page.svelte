<script lang="ts">
	/**
	 * Vérifier son adresse e-mail (FS CPT-01, CPT-08). Le lien prouve l'adresse ; le mot de passe
	 * choisi à l'inscription prouve que cette inscription est bien la sienne (SEC-04) : quelqu'un
	 * d'autre a pu saisir la même adresse. Un mauvais mot de passe n'use pas le lien. La
	 * vérification ne connecte pas.
	 */
	import { _, locale } from 'svelte-i18n';
	import { api, BadRequestError, UnauthorizedError, ValidationError } from '#lib/api/errors.ts';
	import { verifyEmail } from '#lib/api/generated/endpoints/login/login.ts';
	import { accountErrorText, forForm } from '#lib/account/errors.ts';
	import { proposalDraftPath } from '#lib/activities/draft.ts';
	import { createLinkPage } from '#lib/site/link.svelte.ts';
	import LinkButton from '#lib/site/LinkButton.svelte';
	import Panel from '#lib/site/Panel.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';

	// Une proposition commencée sans compte attend la personne (PROP-04).
	const draft = $derived(proposalDraftPath($locale ?? 'fr'));
	const loginTo = $derived(
		draft ? `/account/login?returnTo=${encodeURIComponent(draft)}` : '/account/login'
	);

	const link = createLinkPage<true>();
	let done = $state(false);
	let refused = $state<string>();

	const form = createForm({
		initial: { password: '' },
		validate: ({ password }) => ({
			password: password === '' ? $_('session.login.passwordRequired') : undefined
		}),
		submit: async ({ password }) => {
			refused = undefined;
			try {
				await api(verifyEmail({ token: link.token ?? '', password }));
				return true;
			} catch (error) {
				if (error instanceof BadRequestError) {
					refused = accountErrorText(error);
					return false;
				}
				if (error instanceof UnauthorizedError) {
					const message = $_('account.verify.wrongPassword');
					throw new ValidationError(422, {
						violations: [{ propertyPath: 'password', code: '', message }]
					});
				}
				throw forForm(error);
			}
		},
		onSuccess: (verified) => {
			form.reset({ password: '' });
			done = verified;
		}
	});
</script>

<svelte:head><meta name="referrer" content="no-referrer" /></svelte:head>

{#snippet resend()}
	<LinkButton to="/account/resend-verification" kind="tertiary">
		{$_('account.verification.resend')}
	</LinkButton>
{/snippet}

<Page title={$_('account.verify.title')}>
	{#if done}
		<Panel title={$_('account.verify.done')} tone="success" focus testid="link-done">
			<p>{$_(draft ? 'account.verify.doneDraft' : 'account.verify.doneText')}</p>
			<LinkButton to={loginTo} testid="to-login">{$_('session.login.submit')}</LinkButton>
		</Panel>
	{:else if !link.token}
		<Panel title={$_('account.link.missing')} tone="error" testid="link-failure">
			<p>{$_('account.link.missingText')}</p>
			{@render resend()}
		</Panel>
	{:else}
		{#if refused}
			<div role="alert">
				<Panel title={$_('account.link.refused')} tone="error" testid="link-failure">
					<p>{refused}</p>
					{@render resend()}
				</Panel>
			</div>
		{/if}
		<p class="text">{$_('account.verify.text')}</p>
		<Form
			{form}
			label={$_('account.verify.title')}
			submitLabel={$_('account.verify.submit')}
			guard={false}
		>
			<TextField
				{form}
				name="password"
				type="password"
				label={$_('account.verify.password')}
				help={$_('account.verify.passwordHelp')}
				autocomplete="current-password"
				required
			/>
		</Form>
	{/if}
</Page>

<style>
	.text {
		max-width: 44rem;
		margin-bottom: 1.5rem;
	}
</style>
