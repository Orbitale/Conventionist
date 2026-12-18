<script lang="ts">
	/** Barre de liens (onglets d'un évènement, pages d'une section) : une `nav` nommée, sur une
	 * seule ligne qui défile sur téléphone, page courante signalée par `aria-current`. */
	import AppLink from '#lib/ui/AppLink.svelte';

	let {
		label,
		items,
		current = undefined,
		variant = 'tabs',
		testid = undefined
	}: {
		/** Nom accessible, déjà traduit. */
		label: string;
		/** `to` : chemin sans préfixe de langue ; `label` déjà traduit. */
		items: Array<{ to: string; label: string }>;
		current?: string | undefined;
		variant?: 'tabs' | 'pages';
		testid?: string;
	} = $props();

	let list = $state<HTMLElement>();
	/** Sur téléphone, la barre défile : l'onglet courant reste en vue. */
	$effect(() => {
		void current;
		void items.length;
		const link = list?.querySelector<HTMLElement>('[aria-current]');
		if (list && link) list.scrollLeft = link.offsetLeft - list.offsetLeft - 48;
	});
</script>

<nav class={['link-bar', variant]} aria-label={label} data-testid={testid}>
	<ul bind:this={list}>
		{#each items as item (item.to)}
			<li>
				<AppLink to={item.to} current={item.to === current}>{item.label}</AppLink>
			</li>
		{/each}
	</ul>
</nav>

<style>
	ul {
		display: flex;
		flex-wrap: wrap;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.link-bar :global(a) {
		display: inline-flex;
		align-items: center;
		min-height: 2.75rem;
		padding: 0 1rem;
		color: var(--cds-text-secondary, #525252);
		text-decoration: none;
	}
	.link-bar :global(a:hover) {
		color: var(--cds-text-primary, #161616);
	}
	.link-bar :global(a:focus-visible) {
		outline: 2px solid var(--cds-focus, #0f62fe);
		outline-offset: -2px;
	}
	.tabs {
		border-bottom: 1px solid var(--cds-border-subtle, #c6c6c6);
	}
	.tabs :global(a) {
		margin-bottom: -1px;
		border-bottom: 3px solid transparent;
		font-size: 1rem;
	}
	.tabs :global(a[aria-current]) {
		border-bottom-color: var(--cds-interactive, #0f62fe);
		color: var(--cds-text-primary, #161616);
		font-weight: 600;
	}
	.pages {
		margin-block: 0 1.5rem;
	}
	.pages ul {
		gap: 0.25rem;
	}
	.pages :global(a) {
		min-height: 2rem;
		padding: 0 0.75rem;
		font-size: 0.875rem;
	}
	.pages :global(a[aria-current]) {
		background: var(--cds-layer-selected-01, #e0e0e0);
		color: var(--cds-text-primary, #161616);
		font-weight: 600;
	}
	@media (max-width: 41.98rem) {
		ul {
			flex-wrap: nowrap;
			overflow-x: auto;
			scrollbar-width: thin;
		}
		li {
			flex: none;
		}
		.link-bar :global(a) {
			padding-inline: 0.75rem;
		}
	}
</style>
