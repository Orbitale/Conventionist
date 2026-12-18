<script lang="ts">
	/**
	 * Mise en page du site public (ARCHITECTURE §4.2, FS PUB-10) : en-tête et pied Carbon pilotés
	 * par `src/site.config.ts` (menu, logo, pages supplémentaires de l'instance).
	 */
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { localizePath, splitLocale } from '#lib/i18n/index.ts';
	import { isTauri } from '#lib/instances/platform.ts';
	import { appSiteConfig } from '#lib/instances/site-menu.ts';
	import { siteUrl } from '#lib/instances/site-url.ts';
	import ExternalLink from '#lib/session/ExternalLink.svelte';
	import { signOut } from '#lib/session/sign-out.ts';
	import AppLink from '#lib/ui/AppLink.svelte';
	import { pageContext } from '#lib/ui/page-context.svelte.ts';
	import type { ShellLink } from '#lib/ui/shell/nav.ts';
	import Shell from '#lib/ui/shell/Shell.svelte';
	import { siteLabel } from '#lib/ui/shell/site-config.ts';
	import webSiteConfig from '../../../site.config.ts';
	import type { LayoutData } from './$types';

	let { data, children }: { data: LayoutData; children: Snippet } = $props();

	// L'application sert toutes les instances : ni menu ni logo d'un site en particulier (FS MOB-01).
	const siteConfig = isTauri() ? appSiteConfig : webSiteConfig;

	const siteName = $derived(siteConfig.name ?? instance.info?.name ?? $_('common.appName'));
	const path = $derived(splitLocale(page.url.pathname).path);

	// Le menu de l'en-tête ne porte que des pages du site ; les liens externes vont dans le pied.
	const links = $derived<ShellLink[]>(
		siteConfig.menu
			.filter((item) => item.to !== undefined)
			.map((item) => ({
				label: siteLabel(item.label, data.locale, $_),
				href: localizePath(data.locale, item.to ?? '/'),
				current: item.to === '/' ? path === '/' : path === item.to || path.startsWith(`${item.to}/`)
			}))
	);
</script>

<Shell
	locale={data.locale}
	url={page.url}
	{siteName}
	logo={siteConfig.logo}
	homePath="/"
	{links}
	navLabel={$_('nav.site.label')}
	onlogout={() => void signOut()}
>
	<div class="site">
		{#if pageContext.breadcrumb.length > 1}
			<nav class="crumbs" aria-label={$_('nav.breadcrumb')} data-testid="breadcrumb">
				<ol>
					{#each pageContext.breadcrumb as crumb, index (index)}
						<li>
							{#if crumb.to}
								<AppLink to={crumb.to} class="bx--link">{crumb.label}</AppLink>
							{:else}
								<span aria-current="page">{crumb.label}</span>
							{/if}
						</li>
					{/each}
				</ol>
			</nav>
		{/if}
		{@render children()}
	</div>
	{#snippet footer()}
		<p>{siteName}</p>
		{#if siteConfig.footer.length > 0}
			<ul class="footer-links">
				{#each siteConfig.footer as item, index (index)}
					<li>
						{#if item.to !== undefined}
							<AppLink to={item.to} class="bx--link">
								{siteLabel(item.label, data.locale, $_)}
							</AppLink>
						{:else}
							<ExternalLink href={item.href} showHost>
								{siteLabel(item.label, data.locale, $_)}
							</ExternalLink>
						{/if}
					</li>
				{/each}
			</ul>
		{/if}
		{#if isTauri()}
			<p class="instance-site">
				<ExternalLink href={siteUrl()} showHost>{$_('mobile.instances.site')}</ExternalLink>
			</p>
		{/if}
	{/snippet}
</Shell>

<style>
	/* La remise à zéro de Carbon serre les listes : interligne confortable pour des textes. */
	.site :global(dd),
	.site :global(.rich-text li) {
		font-size: 1rem;
		line-height: 1.5;
	}
	.site :global(dt) {
		line-height: 1.5;
	}
	.crumbs ol {
		display: flex;
		flex-wrap: wrap;
		margin-bottom: 0.5rem;
		font-size: 0.875rem;
	}
	.crumbs li {
		min-width: 0;
		line-height: 1.75rem;
		overflow-wrap: anywhere;
	}
	.crumbs li:not(:last-child)::after {
		margin-inline: 0.5rem;
		color: var(--cds-text-secondary, #525252);
		content: '/' / '';
	}
	.instance-site {
		margin-top: 0.75rem;
	}
	.footer-links {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1.5rem;
		margin-top: 0.5rem;
	}
</style>
