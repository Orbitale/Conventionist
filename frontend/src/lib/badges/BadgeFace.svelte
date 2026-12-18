<script lang="ts">
	/** Aspect d'un badge, à l'échelle : bandeau de couleur, mention, logo, nom. Décoratif. */
	import ApiImage from '#lib/api/ApiImage.svelte';
	import { readableOn } from './entries.ts';

	let {
		label,
		color,
		format,
		logoId = undefined,
		name,
		small = false
	}: {
		label: string;
		color: string;
		format: string;
		logoId?: string | null | undefined;
		name: string;
		small?: boolean;
	} = $props();
</script>

<div class={['face', format === 'a6' ? 'a6' : 'card', { small }]} aria-hidden="true">
	<div class="band" style:background={color} style:color={readableOn(color)}>{label}</div>
	<div class="body">
		{#if logoId}<ApiImage
				src={`/api/files/${encodeURIComponent(logoId)}`}
				alt=""
				class="badge-logo"
			/>{/if}
		<span>{name}</span>
	</div>
</div>

<style>
	.face {
		display: flex;
		flex: none;
		flex-direction: column;
		width: 16rem;
		overflow: hidden;
		border: 1px solid #8d8d8d;
		background: #fff;
		color: #161616;
		container-type: inline-size;
	}
	.small {
		width: 8rem;
	}
	.card {
		aspect-ratio: 86 / 54;
	}
	@media (max-width: 41.98rem) {
		.small {
			width: 6rem;
		}
	}
	.a6 {
		aspect-ratio: 105 / 148;
	}
	.a6.small {
		width: 5.5rem;
	}
	.band {
		padding: 3cqi 4cqi;
		overflow: hidden;
		font-size: 9cqi;
		font-weight: 600;
		line-height: 1.2;
		text-align: center;
		overflow-wrap: anywhere;
	}
	.body {
		display: flex;
		flex: 1;
		flex-direction: column;
		gap: 3cqi;
		align-items: center;
		justify-content: center;
		min-height: 0;
		padding: 3cqi;
		font-size: 11cqi;
		font-weight: 600;
		line-height: 1.15;
		text-align: center;
	}
	.body :global(.badge-logo) {
		max-width: 60%;
		max-height: 40%;
		object-fit: contain;
	}
</style>
