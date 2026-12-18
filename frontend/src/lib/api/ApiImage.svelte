<script lang="ts">
	/**
	 * Image servie par l'API (logo d'instance, plan…) — ARCHITECTURE §4.4.
	 *
	 * Jamais de `<img src="/api/…">` : l'image est chargée par la couche réseau en `Blob` (session,
	 * instance active, cache binaire hors ligne), puis affichée par une URL `blob:`.
	 */
	import { _ } from 'svelte-i18n';
	import { network } from '#lib/offline/network.svelte.ts';
	import { http, type HttpResponse } from './http.ts';

	let {
		src,
		alt,
		width = undefined,
		height = undefined,
		class: className = undefined
	}: {
		/** Chemin d'API de l'image, par exemple `/api/public/maps/{id}/image`. */
		src: string;
		/** Texte alternatif ; chaîne vide pour une image décorative. */
		alt: string;
		width?: number;
		height?: number;
		class?: string;
	} = $props();

	let url = $state<string>();
	let failed = $state(false);

	$effect(() => {
		const path = src;
		// Réessaie au retour du réseau.
		void network.epoch;
		let cancelled = false;
		let created: string | undefined;
		failed = false;

		http<HttpResponse>(path, { method: 'GET', headers: { Accept: 'image/*' } })
			.then((response) => {
				if (cancelled) return;
				if (response.status !== 200 || !(response.data instanceof Blob)) {
					failed = true;
					return;
				}
				created = URL.createObjectURL(response.data);
				url = created;
			})
			.catch(() => {
				if (!cancelled) failed = true;
			});

		return () => {
			cancelled = true;
			if (created) URL.revokeObjectURL(created);
			url = undefined;
		};
	});
</script>

{#if url}
	<img src={url} {alt} {width} {height} class={className} data-testid="api-image" />
{:else if failed}
	<span class="api-image-missing" role={alt ? 'img' : undefined} aria-label={alt || undefined}>
		{alt ? $_('ui.image.unavailable') : ''}
	</span>
{:else}
	<span class="api-image-loading" aria-hidden="true" style:width={width ? `${width}px` : undefined}
	></span>
{/if}

<style>
	img {
		max-width: 100%;
		height: auto;
	}
	.api-image-missing {
		display: inline-block;
		padding: 0.5rem;
		border: 1px dashed var(--cds-border-strong, #8d8d8d);
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.api-image-loading {
		display: inline-block;
		min-width: 2rem;
		min-height: 2rem;
		background: var(--cds-skeleton-background, #e5e5e5);
	}
</style>
