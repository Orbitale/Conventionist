<script lang="ts">
	/**
	 * Mise en page de l'organisation (ARCHITECTURE §4.2) : `ManageLayout` (SvelteAdmin + composants
	 * Carbon de Conventionist), menu agrégé par fragments et filtré par droit, garde de routes.
	 * Un compte sans accès à l'organisation voit la page « accès refusé » dans la mise en page de
	 * « Mon espace », sans menu d'organisation (FS CPT-09).
	 */
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { localizePath } from '#lib/i18n/index.ts';
	import ManageLayout from '#lib/manage/layout/ManageLayout.svelte';
	import { manageContext } from '#lib/manage/layout/manage-context.svelte.ts';
	import { manageMenu } from '#lib/manage/menu/index.ts';
	import RouteGuard from '#lib/session/RouteGuard.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { signOut } from '#lib/session/sign-out.ts';
	import Shell from '#lib/ui/shell/Shell.svelte';
	import type { LayoutData } from './$types';

	let { data, children }: { data: LayoutData; children: Snippet } = $props();

	// Les URL viennent du socle, déjà préfixées par la langue : pas de `resolve()`.
	const navigate = (url: string, options?: { replace?: boolean }) =>
		// eslint-disable-next-line svelte/no-navigation-without-resolve
		goto(url, { replace: options?.replace });

	const allowed = $derived(session.authenticated && session.can('manage'));
	const menu = $derived(manageMenu(session.can));

	async function onlogout() {
		await signOut();
		await navigate(localizePath(data.locale, '/'));
	}
</script>

{#if allowed}
	<ManageLayout
		locale={data.locale}
		currentPath={page.url.pathname}
		url={page.url}
		siteName={instance.info?.name}
		{menu}
		events={manageContext.events}
		{navigate}
		onlogout={() => void onlogout()}
	>
		{@render children()}
	</ManageLayout>
{:else}
	<Shell
		locale={data.locale}
		url={page.url}
		siteName={instance.info?.name ?? $_('common.appName')}
		zoneName={$_('common.zones.manage')}
		homePath="/"
		navLabel={$_('nav.manage.label')}
		onlogout={() => void onlogout()}
	>
		<RouteGuard
			require="manage"
			locale={data.locale}
			url={page.url}
			navigate={(href) => navigate(href, { replace: true })}
		>
			{@render children()}
		</RouteGuard>
	</Shell>
{/if}
