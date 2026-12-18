<script lang="ts" module>
	export type Tone = 'neutral' | 'info' | 'success' | 'attention' | 'error';
</script>

<script lang="ts">
	/** État d'un objet : toujours un texte, la couleur ne fait que le renforcer (A11Y-03). */
	import { Tag } from 'carbon-components-svelte';

	let {
		tone,
		label,
		testid = undefined
	}: { tone: Tone; label: string; testid?: string } = $props();

	const TYPES = {
		neutral: 'gray',
		info: 'blue',
		success: 'green',
		attention: 'purple',
		error: 'red'
	} as const;
</script>

<span class="status" data-testid={testid}><Tag type={TYPES[tone]}>{label}</Tag></span>

<style>
	.status {
		display: inline-flex;
	}
	.status :global(.bx--tag) {
		max-width: none;
		margin: 0;
	}
</style>
