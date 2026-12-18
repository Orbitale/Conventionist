<script lang="ts">
	/**
	 * Écarts entre ce que montre la page et la vraie session : déconnexion que le serveur n'a pas
	 * encore confirmée, compte changé dans un autre onglet pendant une saisie, échéance atteinte.
	 */
	import { _ } from 'svelte-i18n';
	import ActionButton from '#lib/ui/ActionButton.svelte';
	import { retryLogout, session } from './session.svelte.ts';

	let busy = $state(false);

	async function retry() {
		busy = true;
		try {
			await retryLogout();
		} finally {
			busy = false;
		}
	}
</script>

{#if session.changedElsewhere}
	<div
		class="notice"
		role="alert"
		data-testid="session-changed"
		data-reason={session.changedElsewhere}
	>
		<p>
			<strong>{$_(`session.changed.${session.changedElsewhere}`)}</strong>
			{$_('session.changed.text')}
		</p>
		<ActionButton kind="tertiary" size="small" write={false} onclick={() => location.reload()}>
			{$_('session.changed.reload')}
		</ActionButton>
	</div>
{:else if session.logoutPending}
	<div class="notice" role="alert" data-testid="logout-pending">
		<p>
			<strong>{$_('session.logoutPending.title')}</strong>
			{$_('session.logoutPending.text')}
		</p>
		<ActionButton
			kind="tertiary"
			size="small"
			write={false}
			loading={busy}
			onclick={() => void retry()}
		>
			{$_('session.logoutPending.retry')}
		</ActionButton>
	</div>
{/if}

<style>
	.notice {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1rem;
		align-items: center;
		padding: 0.75rem 1rem;
		border-inline-start: 3px solid var(--cds-support-warning, #f1c21b);
		background: var(--cds-layer, #f4f4f4);
		color: var(--cds-text-primary, #161616);
		font-size: 0.875rem;
	}
	p {
		flex: 1 1 20rem;
	}
	strong {
		display: block;
		font-weight: 600;
	}
</style>
