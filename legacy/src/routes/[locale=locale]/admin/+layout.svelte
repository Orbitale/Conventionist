<script lang="ts">
	import { setAdminLocale } from '@orbitale/svelte-admin';
	import type { Snippet } from 'svelte';
	import { onMount } from 'svelte';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { getDashboard, setDashboardContext } from '#lib/admin/dashboard.ts';
	import { adminBase } from '#lib/admin/paths.ts';
	import { rememberListQuery } from '#lib/admin/list-memory.ts';
	import InstanceSwitcher from '#lib/components/instances/InstanceSwitcher.svelte';
	import { accountsEnabled } from '#lib/instances.svelte.ts';
	import { logout } from '#lib/components/auth/logout.ts';
	import Spinner from '#lib/components/display/Spinner.svelte';
	import Dropdown from '#lib/components/Dropdown.svelte';
	import LocaleMenu from '#lib/components/LocaleMenu.svelte';
	import PageTitle from '#lib/components/PageTitle.svelte';
	import { paths, switchLocalePath } from '#lib/components/public/paths.ts';
	import ThemeMenu from '#lib/components/ThemeMenu.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { loadSession, session } from '#lib/stores/session.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import { currentSearch } from '#lib/url.ts';

	let { children }: { children: Snippet } = $props();

	let error: unknown = $state(null);

	// Q-35 (web): the server renders the shell of a logged-in user (session resolved by the root
	// `load`); the pages load their data in the browser, so they render once mounted.
	let mounted = $state(false);

	onMount(() => {
		mounted = true;
		loadSession().catch((e: unknown) => (error = e));
	});

	// Web target without session: to the login page, back here afterwards (AUTH-001, AUTH-002).
	$effect(() => {
		if (session.loaded && !session.user && !error) {
			void goto(paths.login($locale, `${page.url.pathname}${currentSearch()}`), { replace: true });
		}
	});

	// SvelteAdmin dashboard (docs/SVELTEADMIN.md §4) of the URL locale, role and target.
	let dashboard = $derived(
		session.user
			? getDashboard({
					locale: page.params.locale ?? $locale,
					isAdmin: session.user.is_admin,
					isWeb: accountsEnabled()
				})
			: null
	);
	setDashboardContext(() => dashboard);
	let Dashboard = $derived(dashboard?.theme.dashboard);

	// SvelteAdmin's own texts follow the URL locale (ADM-001).
	$effect(() => {
		if (dashboard) {
			setAdminLocale(page.params.locale ?? $locale);
		}
	});

	// Q-15: the breadcrumb of a view/edit page goes back to the list as it was left.
	$effect(() => {
		if (mounted && page.url.pathname.endsWith('/list')) {
			rememberListQuery(page.url.pathname, page.url.search);
		}
	});

	async function signOut() {
		try {
			await logout($locale);
		} catch (e) {
			toast(errorMessage(e, $t), 'danger');
		}
	}
</script>

<!-- Default title of the back office; every page sets its own (Q-05). -->
<PageTitle admin />

<!-- Q-35: the back-office shell is only rendered once the user is known to be logged in (web:
	anonymous page requests are redirected to the login page by the server, `hooks.server.ts`). -->
{#if error}
	<main class="container py-5">
		<div class="alert alert-danger" role="alert">{errorMessage(error, $t)}</div>
	</main>
{:else if !dashboard || !Dashboard || !session.user}
	<main class="container py-5"><Spinner /></main>
{:else}
	<Dashboard {dashboard} currentPath={page.url.pathname}>
		{#snippet brand()}
			<a class="navbar-brand fw-semibold" href={$adminBase}>
				<i class="fas fa-calendar-check text-primary" aria-hidden="true"></i>
				<span class="d-none d-sm-inline">{$t('app.name')}</span>
			</a>
		{/snippet}
		{#snippet topRight()}
			<ul class="navbar-nav ms-auto align-items-lg-center">
				{#if __APP_TARGET__ === 'tauri'}
					<!-- docs/INSTANCES.md §5: instance switcher (Tauri app). -->
					<li class="nav-item"><InstanceSwitcher id="admin-instance-menu" /></li>
				{/if}
				<li class="nav-item"><ThemeMenu /></li>
				<li class="nav-item">
					<!-- ADM-001 / BR-048 (SPEC D-5): the locale is in the URL, as in legacy `/{_locale}/admin`. -->
					<LocaleMenu
						hrefFor={(code) => switchLocalePath(page.url.pathname, currentSearch(), code)}
					/>
				</li>
				<li class="nav-item">
					<Dropdown id="user-menu" label={$t('admin.user_menu')} end>
						{#snippet button()}
							<i class="fas fa-user" aria-hidden="true"></i>
							<span class="d-none d-md-inline ms-1">{session.user?.username}</span>
						{/snippet}
						{#snippet children(close)}
							<li>
								<span class="dropdown-item-text small text-body-secondary">
									{session.user?.username} ({session.user?.email})
								</span>
							</li>
							<li>
								<a class="dropdown-item" href={paths.home($locale)} onclick={close}>
									<i class="fas fa-arrow-left fa-fw" aria-hidden="true"></i>
									{$t('labels.back_to_website')}
								</a>
							</li>
							{#if accountsEnabled()}
								<li>
									<button
										type="button"
										class="dropdown-item"
										onclick={() => {
											close();
											void signOut();
										}}
									>
										<i class="fas fa-arrow-right-from-bracket fa-fw" aria-hidden="true"></i>
										{$t('nav.sign_out')}
									</button>
								</li>
							{/if}
						{/snippet}
					</Dropdown>
				</li>
			</ul>
		{/snippet}
		{#if mounted}
			{@render children()}
		{:else}
			<Spinner />
		{/if}
	</Dashboard>
{/if}
