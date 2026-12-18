<script lang="ts">
	/** QR code dessiné sur l'appareil. Toujours noir sur blanc, marge comprise, même en thème sombre. */
	import { qrMatrix, qrPath } from './qr.ts';

	let { text, label }: { text: string; label: string } = $props();

	const MARGIN = 4;
	const matrix = $derived(qrMatrix(text));
	const size = $derived(matrix.length + 2 * MARGIN);
</script>

<svg
	viewBox={`${-MARGIN} ${-MARGIN} ${size} ${size}`}
	role="img"
	aria-label={label}
	shape-rendering="crispEdges"
	data-testid="qr-code"
>
	<rect x={-MARGIN} y={-MARGIN} width={size} height={size} fill="#fff" />
	<path d={qrPath(matrix)} fill="#000" />
</svg>

<style>
	svg {
		display: block;
		width: 100%;
		max-width: 15rem;
	}
</style>
