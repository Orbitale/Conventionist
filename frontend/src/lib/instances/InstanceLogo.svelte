<script lang="ts">
	/**
	 * Logo d'une instance en image inerte (`<img>` d'un `Blob`, jamais de SVG en ligne, SEC-20 c), ou
	 * initiale du nom. Décoratif : le nom et l'hôte sont toujours écrits à côté.
	 */
	let { name, logo }: { name: string; logo: Blob | null } = $props();

	let url = $state<string>();
	$effect(() => {
		if (!logo) {
			url = undefined;
			return;
		}
		const created = URL.createObjectURL(logo);
		url = created;
		return () => URL.revokeObjectURL(created);
	});
</script>

<span class="logo" aria-hidden="true">
	{#if url}
		<img src={url} alt="" />
	{:else}
		{[...name][0]?.toUpperCase() ?? ''}
	{/if}
</span>

<style>
	.logo {
		display: inline-flex;
		flex: none;
		align-items: center;
		justify-content: center;
		width: 3rem;
		height: 3rem;
		overflow: hidden;
		background: var(--cds-layer-accent, #e0e0e0);
		color: var(--cds-text-primary, #161616);
		font-size: 1.25rem;
		font-weight: 600;
	}
	img {
		width: 100%;
		height: 100%;
		object-fit: contain;
	}
</style>
