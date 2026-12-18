<script lang="ts">
	/**
	 * « Non disponible hors ligne » (FS HL-02) : affiché à la place d'une lecture absente du cache
	 * quand l'appareil est hors ligne. La page se recharge d'elle-même au retour du réseau
	 * (`createQuery` réémet ses lectures).
	 */
	import { _ } from 'svelte-i18n';
	import CloudOffline from 'carbon-icons-svelte/lib/CloudOffline.svelte';
	import type { Snippet } from 'svelte';

	let { children = undefined }: { children?: Snippet } = $props();
</script>

<div class="offline-unavailable" data-testid="offline-unavailable">
	<CloudOffline size={32} aria-hidden="true" />
	<p class="title">{$_('offline.unavailable.title')}</p>
	<p>{$_('offline.unavailable.text')}</p>
	{@render children?.()}
</div>

<style>
	.offline-unavailable {
		padding: 2rem 1rem;
		border: 1px dashed var(--cds-border-strong, #8d8d8d);
		color: var(--cds-text-primary, #161616);
		text-align: center;
	}
	.offline-unavailable :global(svg) {
		fill: var(--cds-icon-secondary, #525252);
	}
	.title {
		margin-block: 0.5rem 0.25rem;
		font-size: 1.125rem;
		font-weight: 600;
	}
	p {
		margin: 0;
	}
</style>
