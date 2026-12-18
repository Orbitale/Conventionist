<script lang="ts">
	/** Image de fond d'un plan, lue par une fonction de l'appelant (voir `LoadPlanImage`). */
	import { _ } from 'svelte-i18n';
	import { network } from '#lib/offline/network.svelte.ts';
	import type { LoadPlanImage } from './types.ts';

	let { imageId, loadImage }: { imageId: string; loadImage: LoadPlanImage } = $props();

	let url = $state<string>();
	let failed = $state(false);

	$effect(() => {
		// Réessaie au retour du réseau.
		void network.epoch;
		let cancelled = false;
		let created: string | undefined;
		failed = false;

		loadImage(imageId)
			.then((blob) => {
				if (cancelled) return;
				created = URL.createObjectURL(blob);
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
	<img src={url} alt="" data-testid="api-image" />
{:else if failed}
	<!-- Le plan reste utilisable par ses pastilles et sa légende. -->
	<p class="missing">{$_('ui.image.unavailable')}</p>
{/if}

<style>
	.missing {
		padding: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
</style>
