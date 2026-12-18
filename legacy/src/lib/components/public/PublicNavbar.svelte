<script lang="ts">
	import { currentSearch } from '#lib/url.ts';
	import { adminBase } from '#lib/admin/paths.ts';
	import { page } from '$app/state';
	import InstanceSwitcher from '#lib/components/instances/InstanceSwitcher.svelte';
	import { accountsEnabled } from '#lib/instances.svelte.ts';
	import { logout } from '#lib/components/auth/logout.ts';
	import LocaleMenu from '#lib/components/LocaleMenu.svelte';
	import ThemeMenu from '#lib/components/ThemeMenu.svelte';
	import { errorMessage } from '#lib/errors.ts';
	import { locale, t } from '#lib/i18n/index.ts';
	import { session } from '#lib/stores/session.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import { paths, switchLocalePath } from './paths.ts';

	// Port of templates/base.html.twig. Account links only exist where the backend has accounts
	// (D-4): the web target, or the Tauri app on a remote instance (docs/INSTANCES.md §5).
	let expanded = $state(false);
	let isWeb = $derived(accountsEnabled());

	$effect(() => {
		void page.url.pathname;
		expanded = false;
	});

	async function signOut() {
		try {
			await logout($locale);
		} catch (error) {
			toast(errorMessage(error, $t), 'danger');
		}
	}
</script>

<nav class="navbar navbar-expand-lg bg-dark" data-bs-theme="dark" aria-label={$t('nav.main')}>
	<div class="container">
		<a class="navbar-brand fw-semibold" href={paths.home($locale)}>
			<i class="fas fa-calendar-check" aria-hidden="true"></i>
			{$t('app.name')}
		</a>
		<button
			class="navbar-toggler"
			type="button"
			aria-controls="public-navbar"
			aria-expanded={expanded}
			aria-label={$t('nav.toggle')}
			onclick={() => (expanded = !expanded)}
		>
			<span class="navbar-toggler-icon"></span>
		</button>
		<div class="collapse navbar-collapse" class:show={expanded} id="public-navbar">
			<ul class="navbar-nav me-auto mb-2 mb-lg-0">
				<li class="nav-item">
					<a class="nav-link" href={paths.home($locale)}>{$t('labels.events')}</a>
				</li>
			</ul>
			<ul class="navbar-nav align-items-lg-center">
				{#if session.user}
					<!-- OQ-025: any logged-in user may use the backoffice. -->
					<li class="nav-item">
						<a class="nav-link" href={$adminBase}>
							<i class="fas fa-gear" aria-hidden="true"></i>
							{$t('nav.link.admin')}
						</a>
					</li>
					{#if isWeb}
						<li class="nav-item">
							<button type="button" class="nav-link" onclick={signOut}>
								<i class="fas fa-arrow-right-from-bracket" aria-hidden="true"></i>
								{$t('nav.sign_out')}
							</button>
						</li>
					{/if}
				{:else if isWeb && session.loaded}
					<li class="nav-item">
						<a class="nav-link" href={paths.register($locale)}>
							<i class="fas fa-user-plus" aria-hidden="true"></i>
							{$t('register')}
						</a>
					</li>
					<li class="nav-item">
						<a class="nav-link" href={paths.login($locale)}>
							<i class="fas fa-right-to-bracket" aria-hidden="true"></i>
							{$t('login.title')}
						</a>
					</li>
				{/if}
				{#if __APP_TARGET__ === 'tauri'}
					<li class="nav-item">
						<InstanceSwitcher />
					</li>
				{/if}
				<li class="nav-item">
					<ThemeMenu />
				</li>
				<li class="nav-item">
					<LocaleMenu
						hrefFor={(code) => switchLocalePath(page.url.pathname, currentSearch(), code)}
					/>
				</li>
			</ul>
		</div>
	</div>
</nav>
