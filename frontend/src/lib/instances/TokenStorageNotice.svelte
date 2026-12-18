<script lang="ts">
	/** Où l'application garde la connexion, quand ce n'est pas le coffre du système (SEC-11). */
	import { _ } from 'svelte-i18n';
	import { instances } from './instances.svelte.ts';
</script>

{#if instances.tokenStorage === 'private_file'}
	<div class="notice" role="note" data-testid="token-storage" data-storage="private_file">
		<strong>{$_('mobile.session.unprotectedTitle')}</strong>
		<p>{$_('mobile.session.unprotected')}</p>
	</div>
{:else if instances.tokenStorage === 'memory'}
	<p class="notice" data-testid="token-storage" data-storage="memory">
		{$_('mobile.session.volatile')}
	</p>
{/if}

<style>
	.notice {
		max-width: 30rem;
		margin-block: 0.5rem 1rem;
		padding: 0.75rem 1rem;
		border-inline-start: 3px solid var(--cds-support-warning, #f1c21b);
		background: var(--cds-layer, #f4f4f4);
		color: var(--cds-text-primary, #161616);
		font-size: 0.875rem;
	}
	strong {
		font-weight: 600;
	}
</style>
