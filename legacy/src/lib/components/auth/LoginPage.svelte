<script lang="ts">
	import { adminBase } from '#lib/admin/paths.ts';
	import { goto } from '$app/navigation';
	import { api_call } from '#lib/api.ts';
	import { paths, safeRedirect } from '#lib/components/public/paths.ts';
	import TextField from '#lib/components/fields/TextField.svelte';
	import { FormState } from '#lib/forms.svelte.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { session } from '#lib/stores/session.svelte.ts';
	import type { CurrentUser } from '#lib/types.ts';
	import AuthCard from './AuthCard.svelte';
	import { globalMessages } from './violations.ts';

	interface Props {
		/** `?target=` (AUTH-002), validated: same-origin paths only (OQ-023, OQ-035). */
		target: string | null;
	}

	let { target }: Props = $props();

	const form = new FormState();
	let username = $state('');
	let password = $state('');

	let destination = $derived(safeRedirect(target) ?? $adminBase);

	// Already logged in: nothing to do here.
	$effect(() => {
		if (session.user) {
			void goto(destination, { replace: true });
		}
	});

	async function submit(event: SubmitEvent) {
		event.preventDefault();
		const user = await form.submit(() => api_call<CurrentUser>('login', { username, password }));
		if (user) {
			session.user = user;
			session.loaded = true;
			await goto(destination);
		}
	}

	let messages = $derived(globalMessages(form.error, $t, ['username', 'password']));
</script>

<AuthCard title={$t('login.title')}>
	<form novalidate onsubmit={submit}>
		{#each messages as message, index (index)}
			<div class="alert alert-danger" role="alert">{message}</div>
		{/each}
		<TextField
			id="login-username"
			label={$t('login.username_or_email')}
			bind:value={username}
			required
			autocomplete="username"
			errors={form.errors('username')}
		/>
		<TextField
			id="login-password"
			type="password"
			label={$t('login.password')}
			bind:value={password}
			required
			autocomplete="current-password"
			maxlength={4096}
			errors={form.errors('password')}
		/>
		<div class="d-flex flex-wrap gap-3 align-items-center justify-content-between">
			<button type="submit" class="btn btn-primary btn-lg" disabled={form.submitting}>
				{#if form.submitting}
					<span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
				{:else}
					<i class="fas fa-right-to-bracket" aria-hidden="true"></i>
				{/if}
				{$t('login.submit')}
			</button>
			<a href={paths.passwordRequest($locale)}>{$t('forgot_password_text')}</a>
		</div>
	</form>
	<p class="mt-4 mb-0">
		{@html $t('no_account_register', { path: paths.register($locale) })}
	</p>
</AuthCard>
