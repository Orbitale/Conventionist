<script lang="ts">
	/**
	 * Écrans de l'application qui ne dépendent d'aucune instance : l'en-tête ne porte que le nom du
	 * produit, la langue et le thème — ni compte, ni menu d'un site.
	 */
	import { Content, Header, HeaderGlobalAction, HeaderUtilities } from 'carbon-components-svelte';
	import Asleep from 'carbon-icons-svelte/lib/Asleep.svelte';
	import Light from 'carbon-icons-svelte/lib/Light.svelte';
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { LOCALES, localizePath, switchLocalePath } from '#lib/i18n/index.ts';
	import FeedbackHost from '#lib/ui/FeedbackHost.svelte';
	import StatusBanners from '#lib/ui/shell/StatusBanners.svelte';
	import { theme, toggleTheme } from '#lib/ui/theme.svelte.ts';
	import type { LayoutData } from './$types';

	let { data, children }: { data: LayoutData; children: Snippet } = $props();

	const others = $derived(LOCALES.filter((candidate) => candidate !== data.locale));
</script>

<Header
	companyName={$_('common.appName')}
	href={localizePath(data.locale, '/instances')}
	uiShellAriaLabel={$_('common.appName')}
>
	<HeaderUtilities>
		{#each others as other (other)}
			<!-- eslint-disable svelte/no-navigation-without-resolve -- chemin interne préfixé par la langue -->
			<a
				class="bx--header__action locale-link"
				href={switchLocalePath(page.url, other)}
				hreflang={other}
				lang={other}
				aria-label={$_(`nav.locale.${other}`)}
			>
				<span aria-hidden="true">{other.toUpperCase()}</span>
			</a>
			<!-- eslint-enable svelte/no-navigation-without-resolve -->
		{/each}
		<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
		<HeaderGlobalAction
			tooltipAlignment="end"
			icon={theme.dark ? Light : Asleep}
			iconDescription={theme.dark ? $_('nav.theme.light') : $_('nav.theme.dark')}
			data-testid="theme-toggle"
			on:click={toggleTheme}
		/>
	</HeaderUtilities>
</Header>

<div class="app-shell">
	<Content tabindex={-1}>
		<StatusBanners />
		<div class="content">{@render children()}</div>
	</Content>
</div>

<FeedbackHost />

<style>
	.app-shell :global(.bx--content) {
		min-height: calc(100vh - 3rem);
		margin-top: 3rem;
		padding: 0;
	}
	.content {
		max-width: 44rem;
		margin-inline: auto;
		padding: 1rem;
	}
	.locale-link {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		color: #f4f4f4;
		font-size: 0.875rem;
		font-weight: 600;
		text-decoration: none;
	}
	.locale-link:focus-visible {
		outline: 2px solid #fff;
		outline-offset: -2px;
	}
</style>
