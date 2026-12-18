<script lang="ts">
	/**
	 * Mise en page Carbon du site public et de « Mon espace » (FS P-7, A11Y-01, A11Y-02) : en-tête
	 * avec lien d'évitement, navigation, bandeaux d'état, contenu principal, pied de page.
	 * L'organisation a sa propre mise en page (`ManageLayout`, SvelteAdmin).
	 */
	import {
		Content,
		Header,
		HeaderNav,
		HeaderNavItem,
		SideNav,
		SideNavItems,
		SideNavLink,
		SkipToContent
	} from 'carbon-components-svelte';
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { localizePath, type Locale } from '#lib/i18n/index.ts';
	import ReauthModal from '#lib/session/ReauthModal.svelte';
	import FeedbackHost from '../FeedbackHost.svelte';
	import HeaderTools from './HeaderTools.svelte';
	import type { PageUrl, ShellLink } from './nav.ts';
	import StatusBanners from './StatusBanners.svelte';

	let {
		locale,
		url,
		siteName,
		zoneName = '',
		homePath,
		logo = undefined,
		links = [],
		navLabel,
		navPlacement = 'header',
		onlogout,
		footer = undefined,
		children
	}: {
		locale: Locale;
		url: PageUrl;
		siteName: string;
		/** Nom de la zone, à côté du nom du site (« Mon espace »). */
		zoneName?: string;
		/** Chemin d'accueil de la zone, sans préfixe de langue. */
		homePath: string;
		logo?: { src: string; alt: string };
		links?: ShellLink[];
		/** Nom accessible de la navigation. */
		navLabel: string;
		/** `header` : liens dans l'en-tête (menu latéral sur petit écran) ; `side` : menu latéral. */
		navPlacement?: 'header' | 'side';
		onlogout: () => void;
		footer?: Snippet;
		children: Snippet;
	} = $props();

	/** Largeur à partir de laquelle Carbon affiche la navigation de l'en-tête (`lg`). */
	const HEADER_NAV_BREAKPOINT = 1056;

	let isSideNavOpen = $state(false);
	let innerWidth = $state(
		typeof window === 'undefined' ? HEADER_NAV_BREAKPOINT : window.innerWidth
	);
	const hasNav = $derived(links.length > 0);
	/** Sur téléphone, l'en-tête n'a la place que du nom de la zone. */
	const zoneOnly = $derived(zoneName !== '' && innerWidth < 672);
	// Liens dans l'en-tête : le menu latéral ne sert que sur petit écran, où l'en-tête les masque.
	const showSideNav = $derived(
		hasNav && (navPlacement === 'side' || innerWidth < HEADER_NAV_BREAKPOINT)
	);
	// Menu latéral permanent sur grand écran : aucun bouton n'y permettrait de le rouvrir.
	const pinned = $derived(navPlacement === 'side' && innerWidth >= HEADER_NAV_BREAKPOINT);
	$effect(() => {
		if (pinned && !isSideNavOpen) isSideNavOpen = true;
	});
</script>

<svelte:window bind:innerWidth />

<Header
	expandedByDefault={navPlacement === 'side'}
	companyName={logo || zoneOnly ? '' : siteName}
	platformName={zoneName}
	href={localizePath(locale, homePath)}
	uiShellAriaLabel={siteName}
	ariaLabelMenu={$_('nav.menu')}
	bind:isSideNavOpen
>
	{#snippet skipToContent()}
		<SkipToContent>{$_('common.skipToContent')}</SkipToContent>
	{/snippet}
	{#snippet platform()}
		{#if logo}<img class="logo" src={logo.src} alt={logo.alt || siteName} />{/if}
		{zoneName}
	{/snippet}
	{#if hasNav && navPlacement === 'header'}
		<HeaderNav aria-label={navLabel}>
			{#each links as link (link.href)}
				<HeaderNavItem href={link.href} text={link.label} isSelected={link.current ?? false} />
			{/each}
		</HeaderNav>
	{/if}
	<HeaderTools {locale} {url} {onlogout} />
</Header>

{#if showSideNav}
	<SideNav bind:isOpen={isSideNavOpen} ariaLabel={navLabel} fixed={false}>
		<SideNavItems>
			{#each links as link (link.href)}
				<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
				<SideNavLink
					href={link.href}
					text={link.label}
					isSelected={link.current ?? false}
					on:click={() => (isSideNavOpen = pinned)}
				/>
			{/each}
		</SideNavItems>
	</SideNav>
{/if}

<div class="shell">
	<!-- tabindex=-1 : le lien d'évitement y dépose réellement le focus, dans tous les navigateurs. -->
	<Content tabindex={-1}>
		<StatusBanners />
		<div class="shell-content">
			{@render children()}
		</div>
	</Content>

	{#if footer}
		<footer class="shell-footer">
			{@render footer()}
		</footer>
	{/if}
</div>

<FeedbackHost />
<ReauthModal />

<style>
	.shell {
		display: flex;
		flex-direction: column;
		min-height: 100vh;
	}
	.shell :global(.bx--content) {
		flex: 1;
		/* L'en-tête Carbon est fixe (3rem) : le contenu commence dessous. */
		margin-top: 3rem;
		padding: 0;
	}
	.shell-content {
		max-width: 99rem;
		margin-inline: auto;
		padding: 1rem;
	}
	.shell-footer {
		padding: 1.5rem 1rem;
		border-top: 1px solid var(--cds-border-subtle, #e0e0e0);
		background: var(--cds-layer, #f4f4f4);
		color: var(--cds-text-secondary, #525252);
		font-size: 0.875rem;
	}
	.logo {
		max-height: 2rem;
		margin-inline-end: 0.5rem;
		vertical-align: middle;
	}
	/* Le menu latéral est fixe sur grand écran (16rem). */
	@media (min-width: 66rem) {
		:global(.bx--side-nav) ~ .shell {
			margin-inline-start: 16rem;
		}
	}
	@media print {
		:global(.bx--side-nav) ~ .shell {
			margin: 0;
		}
	}
	@media (min-width: 42rem) {
		.shell-content {
			padding: 1.5rem 2rem;
		}
	}
</style>
