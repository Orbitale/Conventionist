<script lang="ts">
	import { goto } from '$app/navigation';
	import { onMount } from 'svelte';
	import { adminPath } from '#lib/admin/paths.ts';
	import { api_call, ApiError } from '#lib/api.ts';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import TextField from '#lib/components/fields/TextField.svelte';
	import { paths } from '#lib/components/public/paths.ts';
	import { FormState } from '#lib/forms.svelte.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { loadSession, session } from '#lib/stores/session.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import type { CurrentUser, EmailVerificationInfo } from '#lib/types.ts';
	import AuthCard from './AuthCard.svelte';
	import PasswordRules from './PasswordRules.svelte';
	import { passwordViolations } from './password-check.ts';
	import { globalMessages } from './violations.ts';

	/** Token of the verification link (`?token=`, AUTH-008), kept in memory only (F-17). */
	let { token }: { token: string | null } = $props();

	// Port of `RegistrationController::verifyUserEmail` + `renderVerifiedLogin` (SPEC D-5), with
	// the QUIRKS-1 fixes:
	// - Q-07: an account created by a public form never chose a password: the link asks for a new
	//   password (`check_email_verification` tells which form to show);
	// - Q-11: a successful verification logs the user in (or keeps their session): no second login,
	//   straight to the back office.
	const form = new FormState();
	let username = $state('');
	let password = $state('');
	let newPassword = $state('');
	let repeat = $state('');
	let status: 'loading' | 'form' | 'set_password' | 'invalid' = $state('loading');
	let accountName = $state('');

	// QUIRKS-2 N-08: a link that expired or was already used: a new one can be requested
	// (`resend_verification_email`), or the user logs in / resets the password.
	const resendForm = new FormState();
	let resendEmail = $state('');
	let resent = $state(false);

	async function resend(event: SubmitEvent) {
		event.preventDefault();
		resent = false;
		const params: Record<string, unknown> = { locale: $locale };
		if (!session.user) {
			if (!resendEmail.trim()) {
				resendForm.fail([{ field: 'email', message: 'validators.email_blank' }]);
				return;
			}
			params.email = resendEmail.trim();
		}
		const done = await resendForm.submit(() => api_call<null>('resend_verification_email', params));
		resent = done !== undefined;
	}

	/** The token is not this account's, or expired / already used: legacy → registration page. */
	function isTokenError(error: unknown): boolean {
		return (
			error instanceof ApiError &&
			error.code === 'validation_failed' &&
			error.violations.some((violation) => violation.field === 'token')
		);
	}

	async function verified(user: CurrentUser | null | undefined) {
		if (user && typeof user === 'object' && 'id' in user) {
			session.user = user;
			session.loaded = true;
		}
		if (session.user) {
			toast($t('registration.verify.success_logged_in'));
			await goto(adminPath($locale));
		} else {
			// Older backends did not open a session: the login page, as the legacy app did.
			toast($t('registration.verify.success'));
			await goto(paths.login($locale));
		}
	}

	async function verify(params: Record<string, unknown>) {
		const user = await form.submit(() => api_call<CurrentUser | null>('verify_email', params));
		if (user !== undefined) {
			await verified(user);
			return true;
		}
		if (isTokenError(form.error)) {
			status = 'invalid';
		}
		return false;
	}

	onMount(() => {
		if (!token) {
			status = 'invalid';
			return;
		}
		const value = token;
		void (async () => {
			let info: EmailVerificationInfo | null = null;
			try {
				info = await api_call<EmailVerificationInfo>('check_email_verification', { token: value });
			} catch (error) {
				if (isTokenError(error)) {
					form.error = error;
					status = 'invalid';
					// The right actions depend on whether the user is logged in (N-08).
					void loadSession().catch(() => null);
					return;
				}
				// Network trouble: the legacy login form still works.
			}
			if (info?.needs_password) {
				accountName = info.username;
				status = 'set_password';
				return;
			}
			username = info?.username ?? '';
			const user = await loadSession().catch(() => null);
			if (!user) {
				status = 'form';
				return;
			}
			if (!(await verify({ token: value })) && status === 'loading') {
				status = 'form';
			}
		})();
	});

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		await verify({ token, username, password });
	}

	async function submitPassword(event: SubmitEvent) {
		event.preventDefault();
		// Q-08: every broken password rule at once, before the round trip.
		const violations = passwordViolations(newPassword, {
			repeat,
			field: 'newPassword',
			repeatField: 'repeat'
		});
		if (violations.length > 0) {
			form.fail(violations);
			return;
		}
		await verify({ token, newPassword });
	}

	let messages = $derived(
		globalMessages(form.error, $t, ['username', 'password', 'newPassword', 'repeat'])
	);
</script>

<AuthCard title={$t('registration.verify.title')}>
	{#if status === 'loading'}
		<Spinner />
	{:else if status === 'invalid'}
		<div class="alert alert-danger" role="alert">
			{token
				? form.error
					? messages.join(' ')
					: $t('registration.verify.invalid')
				: $t('registration.verify.missing_token')}
		</div>
		{#if token}
			<form novalidate onsubmit={resend} class="mb-3">
				<p class="mb-2">
					{session.user
						? $t('registration.verify.resend_help_logged_in', { email: session.user.email })
						: $t('registration.verify.resend_help')}
				</p>
				{#if !session.user}
					<TextField
						id="verify-resend-email"
						type="email"
						label={$t('labels.email')}
						bind:value={resendEmail}
						required
						autocomplete="email"
						errors={resendForm.errors('email')}
					/>
				{/if}
				{#each globalMessages(resendForm.error, $t, ['email']) as message, index (index)}
					<div class="alert alert-danger" role="alert">{message}</div>
				{/each}
				<button type="submit" class="btn btn-primary" disabled={resendForm.submitting}>
					{#if resendForm.submitting}
						<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
					{:else}
						<i class="fas fa-envelope" aria-hidden="true"></i>
					{/if}
					{$t('registration.verify.resend')}
				</button>
				{#if resent}
					<div class="alert alert-success mt-3 mb-0" role="status">
						{$t('registration.verify.resent')}
					</div>
				{/if}
			</form>
		{/if}
		<p class="d-flex flex-wrap gap-3 mb-0 small">
			{#if session.user}
				<a href={adminPath($locale)}>{$t('nav.link.admin')}</a>
			{:else}
				<a href={paths.login($locale)}>{$t('login.title')}</a>
				<a href={paths.passwordRequest($locale)}>{$t('forgot_password_text')}</a>
				<a href={paths.register($locale)}>{$t('register')}</a>
			{/if}
		</p>
	{:else if status === 'set_password'}
		<div class="alert alert-info" role="status">
			{$t('registration.verify.set_password', { username: accountName })}
		</div>
		<form novalidate onsubmit={submitPassword}>
			{#each messages as message, index (index)}
				<div class="alert alert-danger" role="alert">{message}</div>
			{/each}
			<!-- Lets password managers save the new password with the right account. -->
			<input type="hidden" name="username" autocomplete="username" value={accountName} />
			<TextField
				id="verify-new-password"
				type="password"
				label={$t('password_reset.form.new_password')}
				bind:value={newPassword}
				required
				maxlength={4096}
				autocomplete="new-password"
				describedby="verify-password-rules"
				errors={form.errors('newPassword')}
			/>
			<PasswordRules id="verify-password-rules" password={newPassword} />
			<TextField
				id="verify-repeat"
				type="password"
				label={$t('password_reset.form.repeat_password')}
				bind:value={repeat}
				required
				maxlength={4096}
				autocomplete="new-password"
				errors={form.errors('repeat')}
			/>
			<button type="submit" class="btn btn-primary" disabled={form.submitting}>
				{#if form.submitting}
					<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
				{/if}
				{$t('registration.verify.set_password_submit')}
			</button>
		</form>
	{:else}
		<div class="alert alert-info" role="status">{$t('registration.verify.login_required')}</div>
		<form novalidate onsubmit={submit}>
			{#each messages as message, index (index)}
				<div class="alert alert-danger" role="alert">{message}</div>
			{/each}
			<TextField
				id="verify-username"
				label={$t('login.username_or_email')}
				bind:value={username}
				required
				autocomplete="username"
				errors={form.errors('username')}
			/>
			<TextField
				id="verify-password"
				type="password"
				label={$t('login.password')}
				bind:value={password}
				required
				autocomplete="current-password"
				maxlength={4096}
				errors={form.errors('password')}
			/>
			<p class="small">
				<a href={paths.passwordRequest($locale)}>{$t('forgot_password_text')}</a>
			</p>
			<button type="submit" class="btn btn-primary btn-lg" disabled={form.submitting}>
				{#if form.submitting}
					<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
				{:else}
					<i class="fas fa-right-to-bracket" aria-hidden="true"></i>
				{/if}
				{$t('login.submit')}
			</button>
		</form>
	{/if}
</AuthCard>
