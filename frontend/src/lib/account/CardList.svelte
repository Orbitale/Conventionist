<script lang="ts" generics="T">
	/** Liste d'objets (`ItemCard`). */
	import type { Snippet } from 'svelte';

	let {
		items,
		key,
		children,
		testid = undefined
	}: {
		items: readonly T[];
		key: (item: T) => string;
		children: Snippet<[T]>;
		testid?: string;
	} = $props();
</script>

<ul data-testid={testid}>
	{#each items as item (key(item))}
		<li>{@render children(item)}</li>
	{/each}
</ul>

<style>
	ul {
		display: grid;
		gap: 0.5rem;
		max-width: 52rem;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		min-width: 0;
	}
</style>
