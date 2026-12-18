<script lang="ts">
	/**
	 * Mise en page de « Mon espace » (ARCHITECTURE §4.2, FS CPT-07, CPT-09) : navigation agrégée
	 * par fragments (`src/lib/account/nav/*.ts`), accès à l'organisation et à l'instance selon les
	 * droits, garde de routes. Les pages du groupe `(anonymous)` (connexion, création de compte,
	 * mot de passe oublié…) sont ouvertes aux visiteurs.
	 */
	import { Breadcrumb, BreadcrumbItem } from 'carbon-components-svelte';
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { instance } from '#lib/api/instance.svelte.ts';
	import { localizePath, splitLocale } from '#lib/i18n/index.ts';
	import InstanceBadge from '#lib/instances/InstanceBadge.svelte';
	import { isTauri } from '#lib/instances/platform.ts';
	import RouteGuard from '#lib/session/RouteGuard.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { signOut } from '#lib/session/sign-out.ts';
	import { pageContext } from '#lib/ui/page-context.svelte.ts';
	import { accountNav } from '#lib/ui/shell/account-nav.ts';
	import { activeRoute, visibleNav, type NavItem, type ShellLink } from '#lib/ui/shell/nav.ts';
	import Shell from '#lib/ui/shell/Shell.svelte';
	import type { LayoutData } from './$types';

	let { data, children }: { data: LayoutData; children: Snippet } = $props();

	const open = $derived(page.route.id?.includes('/(anonymous)/') ?? false);
	const path = $derived(splitLocale(page.url.pathname).path);
	/** Proposer une activité sert aux visiteurs comme aux personnes connectées. */
	const proposing = $derived(path === '/account/propose');
	/**
	 * Une page ouverte s'affiche avant que la session soit connue. Le menu latéral qui surgirait
	 * ensuite pousserait le contenu sous le doigt (un clic sur « Confirmer » suivrait un lien du
	 * menu) : ces pages n'en ont pas. « Proposer », qui l'affiche, attend de connaître la session.
	 */
	const withNav = $derived(session.authenticated && (!open || proposing));
	const guardOpen = $derived(open && !(proposing && session.status === 'unknown'));

	/** Les espaces s'additionnent (FS P-5) : accès à l'organisation et à l'instance selon les droits. */
	const otherSpaces: NavItem[] = [
		{ label: 'nav.manage.open', route: '/manage', right: 'manage', order: 900 },
		{ label: 'nav.instance.open', route: '/manage/instance', right: 'instance', order: 910 }
	];

	const items = $derived(withNav ? visibleNav([...accountNav(), ...otherSpaces], session.can) : []);
	/** Une séance ou une proposition se rattache à « Mes activités ». */
	const section = $derived(
		path.replace(/^\/account\/(sessions|proposals|propose)\b.*/, '/account/activities')
	);
	const active = $derived(activeRoute(items, section));
	const links = $derived<ShellLink[]>(
		items.map((item) => ({
			label: $_(item.label),
			href: localizePath(data.locale, item.route),
			current: item.route === active
		}))
	);

	// eslint-disable-next-line svelte/no-navigation-without-resolve -- chemin interne construit par le socle
	const navigate = (href: string) => goto(href, { replace: true });
</script>

<Shell
	locale={data.locale}
	url={page.url}
	siteName={instance.info?.name ?? $_('common.appName')}
	zoneName={$_('common.zones.account')}
	homePath="/"
	{links}
	navLabel={$_('nav.account.label')}
	navPlacement="side"
	onlogout={() => void signOut()}
>
	<RouteGuard require="account" locale={data.locale} url={page.url} {navigate} open={guardOpen}>
		<div class="account">
			{#if pageContext.breadcrumb.length > 1}
				<Breadcrumb noTrailingSlash aria-label={$_('nav.breadcrumb')} data-testid="breadcrumb">
					{#each pageContext.breadcrumb as { label, to }, index (index)}
						{#if to}
							<BreadcrumbItem href={localizePath(data.locale, to)}>{label}</BreadcrumbItem>
						{:else}
							<BreadcrumbItem isCurrentPage>{label}</BreadcrumbItem>
						{/if}
					{/each}
				</Breadcrumb>
			{/if}
			<!-- Application : à qui s'adressent les identifiants saisis ici (SEC-20 c). -->
			{#if open && isTauri()}<InstanceBadge />{/if}
			{@render children()}
		</div>
	</RouteGuard>
</Shell>

<style>
	/* La remise à zéro de Carbon serre les listes : interligne confortable pour des textes. */
	.account :global(:is(dt, dd, li, .rich-text li)) {
		line-height: 1.5;
	}
	.account :global(:is(dd, .rich-text li)) {
		font-size: 1rem;
	}
</style>
