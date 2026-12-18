<script lang="ts">
	import { api_call } from '#lib/api.ts';
	import { paths } from '#lib/components/public/paths.ts';
	import TextField from '#lib/components/fields/TextField.svelte';
	import { FormState } from '#lib/forms.svelte.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { queryParam } from '#lib/url.ts';
	import AuthCard from './AuthCard.svelte';
	import { resetLinkError } from './reset-session.ts';
	import { globalMessages } from './violations.ts';

	// Port of templates/reset_password/request.html.twig + confirm_token_sent.html.twig (AUTH-009).
	const form = new FormState();
	let email = $state('');
	let sent = $state(false);

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		const done = await form.submit(() =>
			api_call('request_password_reset', { email, locale: $locale })
		);
		// BR-042: same outcome whether the e-mail exists or not.
		if (done !== undefined) {
			sent = true;
		}
	}

	function retry(event: MouseEvent) {
		event.preventDefault();
		sent = false;
		email = '';
	}

	let messages = $derived(globalMessages(form.error, $t, ['email']));
	// Q-09: why the reset link of the e-mail could not be used (see `reset-session.ts`).
	let linkError = $derived(resetLinkError(queryParam('error')));
</script>

<AuthCard title={sent ? $t('password_reset.sent_title') : $t('forgot_password.request.title')}>
	{#if sent}
		<div role="status">
			<!-- The translation contains a "try again" link (legacy key). -->
			<p>
				{@html $t('password_reset.success', {
					expires_in: $t('password_reset.expires_in'),
					path: paths.passwordRequest($locale)
				})}
			</p>
		</div>
		<p class="d-flex gap-3">
			<button type="button" class="btn btn-link p-0" onclick={retry}>
				{$t('password_reset.try_again')}
			</button>
			<a href={paths.home($locale)}>
				<i class="fas fa-arrow-left" aria-hidden="true"></i>
				{$t('link.back_home')}
			</a>
		</p>
	{:else}
		{#if linkError}
			<div class="alert alert-warning" role="alert">
				<i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
				{$t(`password_reset.${linkError}`)}
				{$t('password_reset.request_new_link')}
			</div>
		{/if}
		<form novalidate onsubmit={submit}>
			{#each messages as message, index (index)}
				<div class="alert alert-danger" role="alert">{message}</div>
			{/each}
			<TextField
				id="reset-email"
				type="email"
				label={$t('email_address')}
				bind:value={email}
				required
				autocomplete="email"
				help={$t('forgot_password.request.help')}
				errors={form.errors('email')}
			/>
			<button type="submit" class="btn btn-primary" disabled={form.submitting || !email.trim()}>
				{#if form.submitting}
					<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
				{/if}
				{$t('password_reset.submit')}
			</button>
		</form>
	{/if}
</AuthCard>
