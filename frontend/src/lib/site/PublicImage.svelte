<script lang="ts">
	/** Image publique d'un évènement (affiche) ; rien n'est affiché si elle manque. */
	import { network } from '#lib/offline/network.svelte.ts';
	import { loadPublicImage } from './public-file.ts';

	let { imageId, alt = '' }: { imageId: string; alt?: string } = $props();

	let url = $state<string>();

	$effect(() => {
		void network.epoch;
		let cancelled = false;
		let created: string | undefined;
		loadPublicImage(imageId)
			.then((blob) => {
				if (cancelled) return;
				created = URL.createObjectURL(blob);
				url = created;
			})
			.catch(() => undefined);
		return () => {
			cancelled = true;
			if (created) URL.revokeObjectURL(created);
			url = undefined;
		};
	});
</script>

{#if url}<img src={url} {alt} />{/if}

<style>
	img {
		display: block;
		width: 100%;
		height: 100%;
		object-fit: cover;
	}
</style>
