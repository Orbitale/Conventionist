<script lang="ts">
	import 'bootstrap/dist/css/bootstrap.min.css';
	import '@fortawesome/fontawesome-free/css/all.min.css';
	import '../app.css';
	import bootstrapJs from 'bootstrap/dist/js/bootstrap.bundle.min.js?url';
	import type { Snippet } from 'svelte';
	import { onMount, untrack } from 'svelte';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import { APP_TARGET } from '#lib/api.ts';
	import ConfirmModal from '#lib/components/ConfirmModal.svelte';
	import InstanceUnreachableAlert from '#lib/components/instances/InstanceUnreachableAlert.svelte';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import Toasts from '#lib/components/Toasts.svelte';
	import { locale, t } from '#lib/i18n/index.ts';
	import { pathLocale } from '#lib/components/public/paths.ts';
	import { dataVersion, resetDemoData } from '#lib/stores/demo-data.svelte.ts';
	import { seedSession, session } from '#lib/stores/session.svelte.ts';
	import { applyTheme } from '#lib/stores/theme.svelte.ts';
	import type { LayoutData } from './$types';

	let { children, data }: { children: Snippet; data: LayoutData } = $props();

	// Q-35 (web): the user resolved for this page by the root `load`, before anything renders.
	untrack(() => {
		if (!browser || (data.sessionUser !== undefined && !session.loaded)) {
			seedSession(data.sessionUser);
		}
	});

	// SSR / prerendering: the `locale` store is module state shared by every request of the server,
	// so another request may have changed it since this one's loads ran. Rendering is synchronous:
	// setting it here, from this request's URL, makes the whole render use the page's locale (the
	// browser then applies its own rules, `#lib/i18n`).
	if (!browser) {
		locale.set(pathLocale(page.url.pathname));
	}

	onMount(() => {
		applyTheme();
		const media = window.matchMedia?.('(prefers-color-scheme: dark)');
		media?.addEventListener('change', applyTheme);
		return () => media?.removeEventListener('change', applyTheme);
	});
</script>

<svelte:head>
	<script src={bootstrapJs}></script>
</svelte:head>

<!-- Default title; every page sets its own (Q-05). -->
<PageTitle />

{#if APP_TARGET === 'demo'}
	<div class="alert alert-warning rounded-0 mb-0 py-1 small text-center" role="note">
		<i class="fas fa-flask" aria-hidden="true"></i>
		{$t('app.demo_banner')}
		<!-- Q-31: the banner promises a reset: here it is. -->
		<button
			type="button"
			class="btn btn-link btn-sm p-0 ms-1 align-baseline"
			onclick={resetDemoData}
		>
			{$t('demo.reset.button')}
		</button>
	</div>
{/if}

{#if __APP_TARGET__ === 'tauri'}
	<!-- docs/INSTANCES.md §5: the remote instance cannot be reached. -->
	<InstanceUnreachableAlert />
{/if}

<!-- A demo data reset re-creates the page, which reloads its data. -->
{#key dataVersion.value}
	{@render children()}
{/key}

<ConfirmModal />
<Toasts />
