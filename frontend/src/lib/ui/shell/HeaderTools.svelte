<script lang="ts">
	/**
	 * Outils de l'en-tête du site public et de « Mon espace » : langue (même page, FS PUB-11),
	 * thème clair / sombre (FS P-7), compte (connexion, mon espace, déconnexion).
	 */
	import { HeaderGlobalAction, HeaderUtilities } from 'carbon-components-svelte';
	import Asleep from 'carbon-icons-svelte/lib/Asleep.svelte';
	import Light from 'carbon-icons-svelte/lib/Light.svelte';
	import Login from 'carbon-icons-svelte/lib/Login.svelte';
	import Logout from 'carbon-icons-svelte/lib/Logout.svelte';
	import UserAvatar from 'carbon-icons-svelte/lib/UserAvatar.svelte';
	import { _ } from 'svelte-i18n';
	import { LOCALES, localizePath, switchLocalePath, type Locale } from '#lib/i18n/index.ts';
	import { loginPath } from '#lib/session/return-path.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { theme, toggleTheme } from '../theme.svelte.ts';
	import type { PageUrl } from './nav.ts';

	let {
		locale,
		url,
		onlogout
	}: {
		locale: Locale;
		url: PageUrl;
		onlogout: () => void;
	} = $props();

	const others = $derived(LOCALES.filter((candidate) => candidate !== locale));
	const returnTo = $derived(url.pathname + url.search);
</script>

<HeaderUtilities>
	{#each others as other (other)}
		<!-- eslint-disable svelte/no-navigation-without-resolve -- chemin interne préfixé par la langue -->
		<!-- Le nom accessible reprend le texte visible (WCAG 2.5.3). -->
		<a
			class="bx--header__action locale-link"
			href={switchLocalePath(url, other)}
			hreflang={other}
			lang={other}
			data-testid={`locale-${other}`}
			aria-label={`${other.toUpperCase()} – ${$_(`nav.locale.${other}`)}`}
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
	{#if session.authenticated}
		<HeaderGlobalAction
			tooltipAlignment="end"
			icon={UserAvatar}
			iconDescription={$_('nav.account.open', {
				values: { name: session.account?.displayName ?? '' }
			})}
			href={localizePath(locale, '/account')}
			data-testid="account-link"
		/>
		<!-- svelte-ignore event_directive_deprecated (composant Carbon en Svelte 4) -->
		<HeaderGlobalAction
			tooltipAlignment="end"
			icon={Logout}
			iconDescription={$_('nav.account.logout')}
			data-testid="logout"
			on:click={onlogout}
		/>
	{:else if session.status === 'anonymous'}
		<HeaderGlobalAction
			tooltipAlignment="end"
			icon={Login}
			iconDescription={$_('nav.account.login')}
			href={loginPath(locale, returnTo)}
			data-testid="login-link"
		/>
	{/if}
</HeaderUtilities>

<style>
	.locale-link {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		color: #f4f4f4;
		font-size: 0.875rem;
		font-weight: 600;
		text-decoration: none;
	}
	.locale-link:hover {
		background: #2c2c2c;
	}
	.locale-link:focus-visible {
		outline: 2px solid #fff;
		outline-offset: -2px;
	}
</style>
