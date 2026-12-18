<script lang="ts">
	/**
	 * Emplacement des bandeaux d'état, sous l'en-tête de chaque zone : hors ligne (FS HL-03) et
	 * démonstration (FS DEMO). Toujours monté : le bandeau hors ligne est une région `status`.
	 */
	import { _ } from 'svelte-i18n';
	import { instance } from '#lib/api/instance.svelte.ts';
	import DemoReset from '#lib/instance/DemoReset.svelte';
	import CompatibilityNotice from '#lib/instances/CompatibilityNotice.svelte';
	import OfflineBanner from '#lib/offline/OfflineBanner.svelte';
	import SessionNotice from '#lib/session/SessionNotice.svelte';
</script>

<div class="status-banners" data-testid="status-banners">
	<OfflineBanner />
	<SessionNotice />
	<CompatibilityNotice />
	{#if instance.info?.demo}
		<p class="demo" data-testid="demo-banner">
			<strong>{$_('common.demo.title')}</strong>
			{$_('common.demo.text')}
			<DemoReset />
		</p>
	{/if}
</div>

<style>
	.status-banners {
		position: sticky;
		top: 3rem;
		z-index: 100;
	}
	.demo {
		margin: 0;
		padding: 0.5rem 1rem;
		/* Couleurs fixes, contrastées dans les deux thèmes (texte blanc sur #0043ce : 8,6:1). */
		background: #0043ce;
		color: #fff;
		font-size: 0.875rem;
	}
	strong {
		font-weight: 600;
	}
</style>
