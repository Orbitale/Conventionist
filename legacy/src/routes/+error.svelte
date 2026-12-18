<script lang="ts">
	import { onMount } from 'svelte';
	import { page } from '$app/state';
	import ErrorContent from '#lib/components/display/ErrorContent.svelte';
	import PublicNavbar from '#lib/components/public/PublicNavbar.svelte';
	import { explicitPathLocale } from '#lib/components/public/paths.ts';
	import { locale, preferredLocale } from '#lib/i18n/index.ts';
	import { loadSession } from '#lib/stores/session.svelte.ts';

	// Errors outside the public layout (unknown URLs...): QUIRKS-2 N-10, the site navbar stays. No
	// route `load` set the locale: the one of the URL (`/en/…`), else the visitor's preference.
	locale.set(explicitPathLocale(page.url.pathname) ?? preferredLocale());
	onMount(() => {
		loadSession().catch(() => null);
	});
</script>

<PublicNavbar />

<main class="container my-4 my-lg-5">
	<ErrorContent />
</main>
