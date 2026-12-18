<script lang="ts">
	/**
	 * Bandeau d'avertissement hors ligne (FS HL-03, A11Y-06) : `role="status"`, présent dans le DOM
	 * en permanence pour que son apparition soit annoncée. Il dit que l'appareil n'est pas connecté,
	 * que les informations peuvent être incomplètes ou anciennes, que les modifications sont
	 * désactivées, et donne la date la plus ancienne des données en cache affichées par la page.
	 *
	 * Il porte aussi l'explication reliée aux contrôles d'écriture désactivés
	 * (`aria-describedby="offline-write-hint"`, FS HL-04).
	 */
	import { _, locale } from 'svelte-i18n';
	import WifiOff from 'carbon-icons-svelte/lib/WifiOff.svelte';
	import { formatDateTime } from '#lib/i18n/format.ts';
	import { OFFLINE_HINT_ID } from './hints.ts';
	import { network } from './network.svelte.ts';
	import { cacheUsage } from './usage.svelte.ts';
</script>

<div
	class={['offline-banner', { visible: !network.online }]}
	role="status"
	aria-live="polite"
	data-testid="offline-banner"
	data-online={network.online}
>
	{#if !network.online}
		<WifiOff size={20} aria-hidden="true" />
		<p>
			<strong>{$_('offline.banner.title')}</strong>
			{$_('offline.banner.text')}
			<span id={OFFLINE_HINT_ID}>{$_('offline.banner.readOnly')}</span>
			{#if cacheUsage.oldest !== null}
				<span data-testid="offline-data-date">
					{$_('offline.banner.dataFrom', {
						values: { date: formatDateTime(cacheUsage.oldest, $locale ?? 'fr') }
					})}
				</span>
			{/if}
		</p>
	{/if}
</div>

<style>
	.offline-banner.visible {
		display: flex;
		gap: 0.75rem;
		align-items: flex-start;
		padding: 0.75rem 1rem;
		/* Couleurs fixes, contrastées dans les deux thèmes (texte #161616 sur #f1c21b : 11,6:1). */
		background: #f1c21b;
		color: #161616;
		border-bottom: 1px solid #8e6a00;
	}
	.offline-banner :global(svg) {
		flex: none;
		margin-top: 0.125rem;
		fill: #161616;
	}
	p {
		margin: 0;
		font-size: 0.875rem;
		line-height: 1.4;
	}
	strong {
		font-weight: 600;
	}
</style>
