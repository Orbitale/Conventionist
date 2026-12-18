<script lang="ts">
	/** Page d'erreur (adresse introuvable…) : même présentation sobre dans les trois zones. */
	import { _ } from 'svelte-i18n';
	import { page } from '$app/state';
	import { preferredLocale, setupI18n, splitLocale } from '#lib/i18n/index.ts';

	const locale = splitLocale(page.url.pathname).locale ?? preferredLocale(navigator.languages);
	setupI18n(locale);

	$effect(() => {
		document.documentElement.lang = locale;
	});
</script>

<svelte:head>
	<title>{$_(page.status === 404 ? 'errors.page.notFoundTitle' : 'errors.page.title')}</title>
</svelte:head>

<main class="error-page" data-testid="error-page">
	<h1>{$_(page.status === 404 ? 'errors.page.notFoundTitle' : 'errors.page.title')}</h1>
	<p>{$_(page.status === 404 ? 'errors.page.notFoundText' : 'errors.page.text')}</p>
	<!-- eslint-disable-next-line svelte/no-navigation-without-resolve -- accueil dans la langue courante -->
	<p><a class="bx--link" href={`/${locale}`}>{$_('errors.page.home')}</a></p>
</main>

<style>
	.error-page {
		max-width: 40rem;
		margin: 4rem auto;
		padding: 1rem;
	}
	h1 {
		margin-bottom: 1rem;
		font-size: 1.75rem;
		font-weight: 400;
	}
	p {
		margin-bottom: 1rem;
	}
</style>
