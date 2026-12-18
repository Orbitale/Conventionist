<script lang="ts">
	/**
	 * Gabarit d'une page : titre unique (`h1`), actions, titre du document, fil d'Ariane et mode
	 * pleine largeur transmis à la mise en page (FS A11Y-02, P-1).
	 *
	 *     <Page title={$_('venues.title')} breadcrumb={[{ label: $_('venues.title') }]}>
	 *       {#snippet actions()}<ActionButton …/>{/snippet}
	 *       …
	 *     </Page>
	 */
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { resetPageContext, setPageContext, type Crumb } from './page-context.svelte.ts';

	let {
		title,
		subtitle = undefined,
		breadcrumb = [],
		fullWidth = false,
		actions = undefined,
		children
	}: {
		title: string;
		subtitle?: string;
		/** Du plus général au plus précis ; le dernier élément est la page courante. */
		breadcrumb?: Crumb[];
		/** Frise, éditeur de plan : toute la largeur de l'écran. */
		fullWidth?: boolean;
		actions?: Snippet;
		children: Snippet;
	} = $props();

	$effect(() => {
		setPageContext({ breadcrumb, fullWidth, title });
		return resetPageContext;
	});

	const siteName = $derived(instance.info?.name ?? $_('common.appName'));
</script>

<svelte:head>
	<title>{title} — {siteName}</title>
</svelte:head>

<div class="page-header">
	<div class="titles">
		<h1 data-testid="page-title">{title}</h1>
		{#if subtitle}<p class="subtitle">{subtitle}</p>{/if}
	</div>
	{#if actions}
		<div class="actions">{@render actions()}</div>
	{/if}
</div>

{@render children()}

<style>
	.page-header {
		display: flex;
		flex-wrap: wrap;
		gap: 1rem;
		align-items: flex-end;
		justify-content: space-between;
		margin-block: 1rem 1.5rem;
	}
	h1 {
		margin: 0;
		font-size: 1.75rem;
		font-weight: 400;
		line-height: 1.25;
		overflow-wrap: anywhere;
	}
	.subtitle {
		margin: 0.25rem 0 0;
		color: var(--cds-text-secondary, #525252);
	}
	.actions {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem;
	}
</style>
