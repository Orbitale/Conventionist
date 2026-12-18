<script lang="ts">
	import { page } from '$app/state';
	import { api_call } from '#lib/api.ts';
	import { accountsEnabled } from '#lib/instances.svelte.ts';
	import { errorMessage } from '#lib/errors.ts';
	import FieldFeedback from '#lib/components/fields/FieldFeedback.svelte';
	import { describedBy } from '#lib/components/fields/describedby.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { session } from '#lib/stores/session.svelte.ts';
	import type { Violation } from '#lib/types.ts';
	import { paths } from './paths.ts';

	interface Props {
		id: string;
		value: string;
		errors?: Violation[];
	}

	let { id, value = $bindable(), errors = [] }: Props = $props();

	// Disabled and prefilled for a logged-in user (and the local administrator, D-4); anonymous web
	// visitors type it, with a link to log in instead (PUB-006, PUB-007, AUTH-002).
	let loggedIn = $derived(session.user !== null);
	let loginUrl = $derived(paths.login($locale, page.url.pathname));
	// Q-07: an e-mail address that already has an account: say what to do (log in, reset the
	// password, or, for an account that never chose one, get the link to choose it).
	let existing = $derived(
		errors.find((error) => error.message === 'validators.email_requires_login')
	);
	// QUIRKS-2 N-09: the generic "you can also log in" hint is hidden while the "account exists"
	// message (with its own links) is shown.
	let help = $derived(
		!loggedIn && accountsEnabled() && !existing
			? $t('event.activity.register_as_attendee.form.email.help', { login_url: loginUrl })
			: undefined
	);
	let passwordNotSet = $derived(Number(existing?.params?.password_not_set ?? 0) === 1);
	let resendMessage: string | null = $state(null);
	let resending = $state(false);

	async function resend() {
		resending = true;
		try {
			await api_call('resend_set_password_email', { email: value, locale: $locale });
			resendMessage = $t('public.existing_account.resent');
		} catch (error) {
			resendMessage = errorMessage(error, $t);
		} finally {
			resending = false;
		}
	}
</script>

<!-- Q-33: the local targets have no accounts; their built-in administrator's e-mail address
	(`local-admin@conventionist.localhost`) looks like leaked test data: no e-mail field there. -->
{#if accountsEnabled()}
	<div class="row mb-3">
		<label class="col-sm-4 col-form-label" for={id}>
			{$t('labels.email')}{#if !loggedIn}<span class="text-danger" aria-hidden="true"> *</span>{/if}
		</label>
		<div class="col-sm-8">
			{#if loggedIn}
				<input {id} type="email" class="form-control" value={session.user?.email ?? ''} disabled />
			{:else}
				<input
					{id}
					type="email"
					class="form-control"
					class:is-invalid={errors.length > 0}
					bind:value
					required
					autocomplete="email"
					aria-invalid={errors.length > 0 ? 'true' : undefined}
					aria-describedby={describedBy(id, errors, help)}
				/>
			{/if}
			<FieldFeedback {id} {errors} />
			{#if existing && !loggedIn}
				<div class="small mt-1 d-flex flex-wrap gap-3 align-items-center">
					{#if passwordNotSet}
						<span class="w-100">{$t('public.existing_account.no_password')}</span>
						<button
							type="button"
							class="btn btn-sm btn-outline-primary"
							disabled={resending}
							onclick={resend}
						>
							<i class="fas fa-envelope" aria-hidden="true"></i>
							{$t('public.existing_account.resend')}
						</button>
					{:else}
						<a href={loginUrl}>{$t('public.existing_account.log_in')}</a>
						<a href={paths.passwordRequest($locale)}>{$t('forgot_password_text')}</a>
					{/if}
				</div>
				{#if resendMessage}
					<div class="small mt-1" role="status">{resendMessage}</div>
				{/if}
			{/if}
			{#if help}
				<!-- The translation contains the login link (legacy key). -->
				<div class="form-text" id="{id}-help">{@html help}</div>
			{/if}
		</div>
	</div>
{/if}
