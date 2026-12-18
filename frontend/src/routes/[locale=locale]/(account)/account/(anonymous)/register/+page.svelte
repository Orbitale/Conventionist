<script lang="ts">
	/**
	 * Créer un compte (FS CPT-01). La réponse est la même que l'adresse soit connue ou non ; si la
	 * création publique est fermée, seule une invitation (gardée dans l'onglet) la permet.
	 */
	import { untrack } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { api } from '#lib/api/errors.ts';
	import { register, resendVerification } from '#lib/api/generated/endpoints/login/login.ts';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { notifyAccountError, submitting } from '#lib/account/errors.ts';
	import { rememberedInvitation } from '#lib/account/invitation-memo.ts';
	import { isEmail, passwordProblem } from '#lib/account/password.ts';
	import Panel from '#lib/site/Panel.svelte';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { notifySuccess } from '#lib/ui/feedback.svelte.ts';
	import Form from '#lib/ui/form/Form.svelte';
	import { createForm } from '#lib/ui/form/form.svelte.ts';
	import TextField from '#lib/ui/form/TextField.svelte';
	import Page from '#lib/ui/Page.svelte';
	import type { PageData } from './$types';
	import { LIMITS } from '#lib/ui/form/limits.ts';

	let { data }: { data: PageData } = $props();

	const invitation = untrack(() => rememberedInvitation());
	const returnTo = $derived(page.url.searchParams.get('returnTo'));
	const loginTo = $derived(
		`/account/login${returnTo ? `?returnTo=${encodeURIComponent(returnTo)}` : ''}`
	);
	const allowed = $derived(instance.info?.registrationOpen !== false || invitation !== undefined);

	let sentTo = $state<string>();
	let resending = $state(false);

	const form = createForm({
		initial: { displayName: '', email: '', password: '' },
		validate: (values) => {
			const problem = passwordProblem(values.password);
			return {
				displayName: values.displayName.trim() ? undefined : $_('account.violation.required'),
				email: isEmail(values.email) ? undefined : $_('account.violation.email'),
				password: problem ? $_(`account.${problem}`) : undefined
			};
		},
		submit: (values) =>
			submitting(
				api(
					register({
						displayName: values.displayName.trim(),
						email: values.email.trim(),
						password: values.password,
						locale: data.locale,
						...(invitation ? { invitationToken: invitation } : {})
					})
				)
			),
		onSuccess: (_result, values) => {
			sentTo = values.email.trim();
			form.reset({ displayName: '', email: '', password: '' });
		}
	});

	async function resend() {
		if (!sentTo) return;
		resending = true;
		try {
			await api(resendVerification({ email: sentTo }));
			notifySuccess($_('account.verification.sent'));
		} catch (error) {
			notifyAccountError(error);
		} finally {
			resending = false;
		}
	}
</script>

<Page title={$_('account.register.title')}>
	{#if sentTo}
		<Panel title={$_('account.register.sentTitle')} tone="success" focus testid="register-sent">
			<p>{$_('account.register.sentText', { values: { email: sentTo } })}</p>
			<p>{$_('account.register.sentSpam')}</p>
			<ActionButton kind="tertiary" onclick={() => void resend()} loading={resending}>
				{$_('account.verification.resend')}
			</ActionButton>
		</Panel>
	{:else if !allowed}
		<Panel title={$_('account.register.closedTitle')} tone="warning" testid="register-closed">
			<p>{$_('account.register.closedText')}</p>
		</Panel>
	{:else}
		<div class="register">
			{#if invitation}<p>{$_('account.register.invitation')}</p>{/if}
			<Form {form} submitLabel={$_('account.register.submit')} label={$_('account.register.title')}>
				<TextField
					{form}
					name="displayName"
					label={$_('account.profile.displayName')}
					help={$_('account.profile.displayNameHelp')}
					autocomplete="name"
					maxlength={LIMITS.name}
					required
				/>
				<TextField
					{form}
					name="email"
					type="email"
					label={$_('session.email')}
					help={$_('account.register.emailHelp')}
					autocomplete="email"
					maxlength={LIMITS.email}
					required
				/>
				<TextField
					{form}
					name="password"
					type="password"
					label={$_('session.password')}
					help={$_('account.password.rules')}
					autocomplete="new-password"
					required
				/>
				<p class="purpose">
					{$_('account.register.purpose')}
					<AppLink to="/privacy" class="bx--link">{$_('account.register.privacy')}</AppLink>
				</p>
			</Form>
		</div>
	{/if}
	<p class="login">
		{$_('account.register.already')}
		<AppLink to={loginTo} class="bx--link">{$_('session.login.submit')}</AppLink>
	</p>
</Page>

<style>
	.register {
		max-width: 30rem;
	}
	.login {
		margin-top: 2rem;
	}
	.purpose {
		margin: 0;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.purpose :global(a),
	.login :global(a) {
		font-size: inherit;
	}
</style>
