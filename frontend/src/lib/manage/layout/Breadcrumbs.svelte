<script lang="ts">
	/** Fil d'Ariane de l'organisation (FS P-1), alimenté par le composant `Page`. */
	import { Breadcrumb, BreadcrumbItem } from 'carbon-components-svelte';
	import { _ } from 'svelte-i18n';
	import { localizePath } from '#lib/i18n/index.ts';
	import type { Crumb } from '#lib/ui/page-context.svelte.ts';

	let { locale, crumbs }: { locale: string; crumbs: Crumb[] } = $props();

	const items = $derived<Crumb[]>([{ label: $_('nav.manage.home'), to: '/manage' }, ...crumbs]);
</script>

{#if crumbs.length > 0}
	<Breadcrumb noTrailingSlash aria-label={$_('nav.breadcrumb')} data-testid="breadcrumb">
		{#each items as crumb, index (index)}
			{#if index === items.length - 1 || !crumb.to}
				<BreadcrumbItem isCurrentPage={index === items.length - 1}>{crumb.label}</BreadcrumbItem>
			{:else}
				<BreadcrumbItem href={localizePath(locale, crumb.to)}>{crumb.label}</BreadcrumbItem>
			{/if}
		{/each}
	</Breadcrumb>
{/if}
