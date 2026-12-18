<script lang="ts">
	/**
	 * Modale de ré-authentification (SEC-24) : mot de passe, et code TOTP si le second facteur est
	 * actif. Montée une fois par mise en page ; ouverte par `withReauthentication()`.
	 */
	import { InlineNotification, Modal, PasswordInput, TextInput } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { errorText } from '#lib/ui/feedback.svelte.ts';
	import { network } from '#lib/offline/network.svelte.ts';
	import { cancelReauthentication, reauth, submitReauthentication } from './reauth.svelte.ts';
	import { session } from './session.svelte.ts';

	let password = $state('');
	let totp = $state('');
	let failure = $state<string>();

	const needsTotp = $derived(session.account?.totpEnabled === true);
	const canSubmit = $derived(
		password !== '' && (!needsTotp || totp.trim() !== '') && network.online && !reauth.busy
	);

	$effect(() => {
		if (!reauth.open) {
			password = '';
			totp = '';
			failure = undefined;
		}
	});

	async function submit() {
		if (!canSubmit) return;
		failure = undefined;
		try {
			await submitReauthentication(password, needsTotp ? totp.trim() : undefined);
		} catch (error) {
			failure = errorText(error);
		}
	}
</script>

{#if reauth.open}
	<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
	<Modal
		open
		hasForm
		size="sm"
		modalHeading={$_('session.reauth.title')}
		primaryButtonText={$_('session.reauth.submit')}
		primaryButtonDisabled={!canSubmit}
		secondaryButtonText={$_('ui.confirm.cancel')}
		iconDescription={$_('ui.close')}
		selectorPrimaryFocus="#reauth-password"
		preventCloseOnClickOutside
		data-testid="reauth-modal"
		on:click:button--secondary={cancelReauthentication}
		on:close={cancelReauthentication}
		on:submit={() => void submit()}
	>
		<p class="intro">{$_('session.reauth.text')}</p>
		{#if reauth.failed || failure}
			<InlineNotification
				kind="error"
				role="alert"
				lowContrast
				hideCloseButton
				title={failure ?? $_('session.reauth.failed')}
			/>
		{/if}
		{#if !network.online}
			<p class="intro">{$_('offline.formDisabled')}</p>
		{/if}
		<PasswordInput
			id="reauth-password"
			labelText={$_('session.password')}
			autocomplete="current-password"
			hidePasswordLabel={$_('ui.form.hidePassword')}
			showPasswordLabel={$_('ui.form.showPassword')}
			bind:value={password}
		/>
		{#if needsTotp}
			<div class="totp">
				<TextInput
					id="reauth-totp"
					labelText={$_('session.totp')}
					helperText={$_('session.totpHelp')}
					autocomplete="one-time-code"
					inputmode="numeric"
					bind:value={totp}
				/>
			</div>
		{/if}
	</Modal>
{/if}

<style>
	.intro {
		margin-bottom: 1rem;
	}
	.totp {
		margin-top: 1rem;
	}
</style>
