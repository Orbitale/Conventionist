<script lang="ts">
	import type { Snippet } from 'svelte';

	interface Props {
		id: string;
		/** Accessible name of the toggle button. */
		label: string;
		buttonClass?: string;
		/** Align the menu on the right edge. */
		end?: boolean;
		button: Snippet;
		children: Snippet<[() => void]>;
	}

	let { id, label, buttonClass = 'nav-link', end = false, button, children }: Props = $props();

	// Svelte-driven Bootstrap dropdown (no imperative Bootstrap JS).
	let open = $state(false);
	let root: HTMLElement | undefined = $state();

	function close() {
		open = false;
	}

	function handleWindowClick(event: MouseEvent) {
		if (open && root && !root.contains(event.target as Node)) {
			close();
		}
	}

	function handleKeydown(event: KeyboardEvent) {
		if (event.key === 'Escape' && open) {
			close();
			root?.querySelector<HTMLElement>('[aria-haspopup]')?.focus();
		}
	}
</script>

<svelte:window onclick={handleWindowClick} onkeydown={handleKeydown} />

<div class="dropdown" bind:this={root}>
	<button
		type="button"
		class="{buttonClass} dropdown-toggle"
		class:show={open}
		aria-haspopup="true"
		aria-expanded={open}
		aria-controls="{id}-menu"
		aria-label={label}
		title={label}
		onclick={() => (open = !open)}
	>
		{@render button()}
	</button>
	<ul id="{id}-menu" class="dropdown-menu" class:show={open} class:dropdown-menu-end={end}>
		{@render children(close)}
	</ul>
</div>
