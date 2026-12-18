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

	// Port of templates/reset_password/reset.html.twig (AUTH-011). No token here: `reset_password`
	// uses the server-side reset session of the HttpOnly cookie (SPEC D-5).
	const form = new FormState();
	let password = $state('');
	let repeat = $state('');

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		// Q-08: every broken rule (length, strength, confirmation) at once, before the round trip.
		const violations = passwordViolations(password, { repeat });
		if (violations.length > 0) {
			form.fail(violations);
			return;
		}
		const done = await form.submit(() => api_call('reset_password', { password }));
		if (done !== undefined) {
			// Legacy: back to the home page, not logged in.
			toast($t('password_reset.form.success'));
			await goto(paths.home($locale));
		}
	}

	let messages = $derived(globalMessages(form.error, $t, ['password', 'repeat']));
</script>

<AuthCard title={$t('password_reset.form.title')}>
	<form novalidate onsubmit={submit}>
		{#each messages as message, index (index)}
			<div class="alert alert-danger" role="alert">
				{message}
				<a class="alert-link d-block mt-1" href={paths.passwordRequest($locale)}>
					{$t('password_reset.try_again')}
				</a>
			</div>
		{/each}
		<TextField
			id="reset-password"
			type="password"
			label={$t('password_reset.form.new_password')}
			bind:value={password}
			required
			maxlength={4096}
			autocomplete="new-password"
			describedby="reset-password-rules"
			errors={form.errors('password')}
		/>
		<PasswordRules id="reset-password-rules" {password} />
		<TextField
			id="reset-repeat"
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
			{$t('password_reset.form.submit')}
		</button>
	</form>
</AuthCard>
