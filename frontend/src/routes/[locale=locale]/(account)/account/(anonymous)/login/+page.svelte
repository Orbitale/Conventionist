<script lang="ts">
	/**
	 * Connexion (FS CPT-02, CPT-10, DEMO-02, HL-08) : un seul message d'échec (SEC-09), second
	 * facteur demandé dans un second temps, retour à la page d'origine (chemin interne seulement),
	 * choix « appareil personnel ».
	 */
	import { InlineNotification } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { resendVerification } from '#lib/api/generated/endpoints/login/login.ts';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { getTransport } from '#lib/api/transport.ts';
	import { notifyAccountError } from '#lib/account/errors.ts';
	import { forgetInvitation, rememberedInvitation } from '#lib/account/invitation-memo.ts';
	import { localizePath } from '#lib/i18n/index.ts';
	import { safeReturnPath } from '#lib/session/return-path.ts';
	import { login, session } from '#lib/session/session.svelte.ts';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import CheckboxField from '#lib/ui/form/CheckboxField.svelte';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';
	import type { PageData } from './$types';

	let { data }: { data: PageData } = $props();

	type Failure = 'failed' | 'rate_limited' | 'invalid_totp' | 'email_not_verified' | 'disabled';

	let needsTotp = $state(false);
	let failed = $state<Failure>();
	let resending = $state(false);
	// Dans l'application mobile, le cache des espaces connectés est toujours actif (FS HL-08).
	const isApp = getTransport().client === 'app';

	const returnTo = $derived(page.url.searchParams.get('returnTo'));
	const target = $derived.by(() => {
		const fallback = localizePath(data.locale, '/account');
		// Invitation ouverte avant la connexion : on y retourne (le jeton reste dans l'onglet).
		if (!returnTo && rememberedInvitation()) return localizePath(data.locale, '/link/invitation');
		return safeReturnPath(returnTo, fallback);
	});
	const query = $derived(returnTo ? `?returnTo=${encodeURIComponent(returnTo)}` : '');

	// eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin interne validé par safeReturnPath
	const leave = () => goto(target, { replace: true });

	$effect(() => {
		// Déjà connecté : rien à faire ici.
		if (session.authenticated && !form.submitting) void leave();
	});

	const MESSAGES: Record<Failure, string> = {
		failed: 'session.login.failed',
		rate_limited: 'errors.rateLimited',
		invalid_totp: 'account.login.totpFailed',
		email_not_verified: 'account.login.notVerified',
		disabled: 'account.login.disabled'
	};

	function failureOf(code: string | undefined): Failure {
		if (code === 'invalid_totp' || code === 'email_not_verified') return code;
		return code === 'account_disabled' ? 'disabled' : 'failed';
	}

	const form = createForm({
		initial: { email: '', password: '', totp: '', personalDevice: false },
		validate: (values) => ({
			email: values.email.trim() === '' ? $_('session.login.emailRequired') : undefined,
			password: values.password === '' ? $_('session.login.passwordRequired') : undefined,
			totp: needsTotp && values.totp.trim() === '' ? $_('session.login.totpRequired') : undefined
		}),
		submit: async (values) => {
			failed = undefined;
			const outcome = await login({
				email: values.email.trim(),
				password: values.password,
				personalDevice: isApp || values.personalDevice,
				...(needsTotp ? { totp: values.totp.trim() } : {})
			});
			if (outcome.status === 'totp_required') needsTotp = true;
			else if (outcome.status === 'rate_limited') failed = 'rate_limited';
			else if (outcome.status === 'failed') failed = failureOf(outcome.code);
			return outcome;
		},
		onSuccess: async (outcome) => {
			if (outcome.status === 'authenticated') await leave();
			else if (outcome.status === 'totp_required') {
				document.querySelector<HTMLInputElement>('input[name="totp"]')?.focus();
			}
		}
	});

	async function resend() {
		resending = true;
		try {
			await api(resendVerification({ email: form.values.email.trim() }));
			notifySuccess($_('account.verification.sent'));
			failed = undefined;
		} catch (error) {
			notifyAccountError(error);
		} finally {
			resending = false;
		}
	}

	function useDemo(account: { email: string; password: string }) {
		forgetInvitation();
		form.values.email = account.email;
		form.values.password = account.password;
		void form.submit();
	}
</script>

<Page title={$_('session.login.title')}>
	{#if failed}
		<div data-testid="login-failed" data-reason={failed}>
			<InlineNotification
				kind="error"
				role="alert"
				lowContrast
				hideCloseButton
				title={$_(MESSAGES[failed])}
			/>
			{#if failed === 'email_not_verified'}
				<ActionButton
					kind="tertiary"
					onclick={() => void resend()}
					loading={resending}
					testid="resend-verification"
				>
					{$_('account.verification.resend')}
				</ActionButton>
			{:else if failed === 'failed'}
				<!-- Dit à tout le monde : la réponse ne révèle pas si un compte attend sa vérification (SEC-09). -->
				<p data-testid="verify-hint">{$_('account.login.verifyHint')}</p>
			{/if}
		</div>
	{/if}

	<div class="login">
		<Form
			{form}
			guard={false}
			submitLabel={$_('session.login.submit')}
			label={$_('session.login.title')}
		>
			<TextField
				{form}
				name="email"
				type="email"
				label={$_('session.email')}
				autocomplete="username"
				required
			/>
			<TextField
				{form}
				name="password"
				type="password"
				label={$_('session.password')}
				autocomplete="current-password"
				required
			/>
			{#if needsTotp}
				<TextField
					{form}
					name="totp"
					label={$_('session.totp')}
					help={$_('session.totpHelp')}
					autocomplete="one-time-code"
					required
				/>
			{/if}
			{#if !isApp}
				<CheckboxField
					{form}
					name="personalDevice"
					label={$_('session.login.personalDevice')}
					help={$_('session.login.personalDeviceHelp')}
				/>
			{/if}
		</Form>

		<ul class="links">
			<li>
				<AppLink to="/account/forgot-password" class="bx--link">
					{$_('account.login.forgot')}
				</AppLink>
			</li>
			<li>
				<AppLink to="/account/resend-verification" class="bx--link">
					{$_('account.login.resend')}
				</AppLink>
			</li>
			{#if instance.info?.registrationOpen}
				<li>
					<AppLink to={`/account/register${query}`} class="bx--link" data-testid="to-register">
						{$_('account.login.register')}
					</AppLink>
				</li>
			{/if}
		</ul>

		{#if instance.info?.demo && instance.info.demoAccounts.length > 0}
			<section aria-labelledby="demo-accounts" data-testid="demo-accounts">
				<h2 id="demo-accounts">{$_('account.login.demoTitle')}</h2>
				<p>{$_('account.login.demoText')}</p>
				<ul class="demo">
					{#each instance.info.demoAccounts as account (account.email)}
						<li>
							<ActionButton kind="tertiary" size="field" onclick={() => useDemo(account)}>
								{$_(`account.role.${account.role}`)}
							</ActionButton>
						</li>
					{/each}
				</ul>
			</section>
		{/if}
	</div>
</Page>

<style>
	.login {
		max-width: 30rem;
	}
	.links {
		display: grid;
		gap: 0.75rem;
		margin: 2rem 0 0;
		padding: 0;
		list-style: none;
	}
	.links :global(a) {
		display: inline-block;
		min-height: 1.5rem;
	}
	section {
		margin-top: 2.5rem;
	}
	h2 {
		margin-bottom: 0.5rem;
		font-size: 1.25rem;
		font-weight: 600;
	}
	.demo {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
		margin: 1rem 0 0;
		padding: 0;
		list-style: none;
	}
</style>
