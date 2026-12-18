<script lang="ts">
	/**
	 * Lien vers un site tiers dont l'adresse vient de l'API (billetterie, site d'un lieu…) — SEC-08.
	 * N'accepte que `https:` et `mailto:` ; sinon le texte est affiché sans lien. Le lien s'ouvre
	 * dans la même fenêtre (pas de surprise pour les lecteurs d'écran) et ne transmet ni référent
	 * ni accès à la fenêtre d'origine.
	 */
	import type { Snippet } from 'svelte';
	import { safeHref } from './sanitize.ts';

	let {
		href,
		children,
		showHost = false,
		class: className = undefined
	}: {
		href: string | null | undefined;
		children: Snippet;
		/** Affiche l'hôte de destination après le lien (utile quand le libellé est saisi par un tiers). */
		showHost?: boolean;
		class?: string;
	} = $props();

	const safe = $derived(safeHref(href));
	const host = $derived(
		showHost && safe && !safe.startsWith('mailto:') ? new URL(safe).hostname : undefined
	);
</script>

{#if safe}
	<!-- eslint-disable-next-line svelte/no-navigation-without-resolve -- lien externe validé -->
	<a href={safe} rel="noopener noreferrer nofollow" class={['bx--link', className]}>
		{@render children()}{#if host}<span class="host">&nbsp;({host})</span>{/if}
	</a>
{:else}
	<span class={className}>{@render children()}</span>
{/if}

<style>
	a {
		/* Cible d'au moins 24 px de haut, même hors d'une phrase (WCAG 2.5.8). */
		display: inline-block;
		min-height: 1.5rem;
		line-height: 1.5rem;
	}
	.host {
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875em;
	}
</style>
