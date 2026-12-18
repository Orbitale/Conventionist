<script lang="ts">
	/**
	 * À quelle instance s'adressent les identifiants saisis : nom ET hôte, en permanence sur les
	 * écrans de connexion (SEC-20 c, FS MOB-02), avec le moyen d'en changer.
	 */
	import { _ } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { instances } from './instances.svelte.ts';
	import TokenStorageNotice from './TokenStorageNotice.svelte';
</script>

{#if instances.active}
	<div class="instance-badge" data-testid="instance-badge">
		<p>
			<strong>{instances.active.name}</strong>
			<span class="host" data-testid="instance-host">{instances.active.host}</span>
		</p>
		<AppLink to="/instances" class="bx--link">{$_('mobile.instances.change')}</AppLink>
	</div>
	<TokenStorageNotice />
{/if}

<style>
	.instance-badge {
		display: flex;
		flex-wrap: wrap;
		gap: 0.25rem 1rem;
		align-items: center;
		justify-content: space-between;
		max-width: 30rem;
		padding: 0.75rem 1rem;
		border-inline-start: 3px solid var(--cds-interactive, #0f62fe);
		background: var(--cds-layer, #f4f4f4);
	}
	p {
		min-width: 0;
		overflow-wrap: anywhere;
	}
	strong {
		font-weight: 600;
	}
	.host {
		display: block;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.instance-badge :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 2.75rem;
	}
</style>
