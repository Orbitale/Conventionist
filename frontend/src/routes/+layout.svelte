<script lang="ts">
	// Polices servies par le site (jamais par un CDN : voir carbonWithoutRemoteFonts dans vite.config.ts).
	import '@fontsource/ibm-plex-sans/300.css';
	import '@fontsource/ibm-plex-sans/400.css';
	import '@fontsource/ibm-plex-sans/600.css';
	import '@fontsource/ibm-plex-mono/400.css';
	import 'carbon-components-svelte/css/all.css';
	import '../app.css';
	import { onMount } from 'svelte';
	import type { Snippet } from 'svelte';
	import { beforeNavigate, onNavigate } from '$app/navigation';
	import { isTauri } from '#lib/instances/platform.ts';
	import { preload } from '#lib/offline/preload.svelte.ts';
	import { fullReloadIfUpdated } from '#lib/offline/service-worker.ts';
	import { resetCacheUsage } from '#lib/offline/usage.svelte.ts';
	import { startApp } from '#lib/session/boot.ts';

	let { children }: { children: Snippet } = $props();

	onMount(() => startApp());

	// Nouvelle version de l'interface : la prochaine navigation est un chargement complet.
	beforeNavigate((navigation) => void fullReloadIfUpdated(navigation));

	// Le bandeau hors ligne date les données de LA page affichée (FS HL-03).
	onNavigate(() => resetCacheUsage());

	// Fin du préchargement signalée par `data-preload="done"` (FS HL-05).
	$effect(() => {
		document.documentElement.dataset.preload = preload.status;
	});
</script>

{@render children()}

{#if isTauri()}
	{#await import('#lib/instances/FileHandoff.svelte') then { default: FileHandoff }}
		<FileHandoff />
	{/await}
{/if}
