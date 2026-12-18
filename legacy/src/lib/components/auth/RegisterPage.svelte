<script lang="ts">
	import { goto } from '$app/navigation';
	import { api_call } from '#lib/api.ts';
	import { paths } from '#lib/components/public/paths.ts';
	import TextField from '#lib/components/fields/TextField.svelte';
	import { FormState } from '#lib/forms.svelte.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import AuthCard from './AuthCard.svelte';
	import PasswordRules from './PasswordRules.svelte';
	import { passwordViolations } from './password-check.ts';
	import { globalMessages } from './violations.ts';

	// Port of templates/registration/register.html.twig (AUTH-006).
	const form = new FormState();
	let username = $state('');
	let email = $state('');
	let password = $state('');

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		// Q-08: every broken password rule at once, before the round trip.
		const violations = passwordViolations(password);
		if (violations.length > 0) {
			form.fail(violations);
			return;
		}
		const done = await form.submit(() =>
			api_call('register', { payload: { username, email, password, locale: $locale } })
		);
		if (done !== undefined) {
			toast($t('registration.success'));
			await goto(paths.home($locale));
		}
	}

	let messages = $derived(globalMessages(form.error, $t, ['username', 'email', 'password']));
</script>

<AuthCard title={$t('register')}>
	<form novalidate onsubmit={submit}>
		{#each messages as message, index (index)}
			<div class="alert alert-danger" role="alert">{message}</div>
		{/each}
		<TextField
			id="register-username"
			label={$t('registration.username')}
			bind:value={username}
			required
			maxlength={180}
			autocomplete="username"
			errors={form.errors('username')}
		/>
		<TextField
			id="register-email"
			type="email"
			label={$t('email_address')}
			bind:value={email}
			required
			autocomplete="email"
			errors={form.errors('email')}
		/>
		<TextField
			id="register-password"
			type="password"
			label={$t('registration.password.title')}
			bind:value={password}
			required
			maxlength={4096}
			autocomplete="new-password"
			describedby="register-password-rules"
			errors={form.errors('password')}
		/>
		<PasswordRules id="register-password-rules" {password} />
		<button type="submit" class="btn btn-primary btn-lg w-100" disabled={form.submitting}>
			{#if form.submitting}
				<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
			{/if}
			{$t('register')}
		</button>
	</form>
	<p class="mt-4 mb-0">{@html $t('have_account_login', { path: paths.login($locale) })}</p>
</AuthCard>
