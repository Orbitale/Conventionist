<script lang="ts">
	/**
	 * Mise en page de l'organisation (docs/ARCHITECTURE.md §4.1) : SEUL point d'import de
	 * SvelteAdmin. Les pages ne connaissent que ce composant et `Page` ; si SvelteAdmin devait être
	 * remplacé par une implémentation Carbon directe (Header, SideNav, Modal, ToastNotification),
	 * seul ce fichier changerait.
	 *
	 * SvelteAdmin fournit l'en-tête (lien d'évitement), le menu latéral, la modale de confirmation
	 * et les notifications. Conventionist y ajoute, en composants Carbon : le fil d'Ariane, les
	 * bandeaux d'état (hors ligne, démonstration), le sélecteur d'évènement courant et le mode
	 * pleine largeur (frise, éditeur de plan).
	 */
	import {
		CallbackAction,
		defaultAdminConfig,
		pushNotification,
		requestConfirm,
		Submenu,
		UrlAction,
		type AdminConfig
	} from '@orbitale/svelte-admin';
	import { CarbonAdminLayout } from '@orbitale/svelte-admin/themes/svelte/carbon';
	import Asleep from 'carbon-icons-svelte/lib/Asleep.svelte';
	import Light from 'carbon-icons-svelte/lib/Light.svelte';
	import Translate from 'carbon-icons-svelte/lib/Translate.svelte';
	import UserAvatar from 'carbon-icons-svelte/lib/UserAvatar.svelte';
	import type { Snippet } from 'svelte';
	import { _ } from 'svelte-i18n';
	import {
		LOCALES,
		localizePath,
		splitLocale,
		switchLocalePath,
		type Locale
	} from '#lib/i18n/index.ts';
	import type { ManageMenuItem } from '#lib/manage/menu/index.ts';
	import ReauthModal from '#lib/session/ReauthModal.svelte';
	import { setFeedbackSink } from '#lib/ui/feedback.svelte.ts';
	import { pageContext } from '#lib/ui/page-context.svelte.ts';
	import { activeRoute } from '#lib/ui/shell/nav.ts';
	import StatusBanners from '#lib/ui/shell/StatusBanners.svelte';
	import { theme as currentTheme, toggleTheme } from '#lib/ui/theme.svelte.ts';
	import Breadcrumbs from './Breadcrumbs.svelte';
	import EventSwitcher from './EventSwitcher.svelte';
	import { currentEventId, type ManageEvent } from './manage-context.svelte.ts';

	let {
		locale,
		currentPath,
		url = undefined,
		siteName = undefined,
		menu = [],
		events = [],
		navigate,
		onlogout = undefined,
		children
	}: {
		locale: Locale;
		/** Chemin courant, pour surligner l'entrée active du menu. */
		currentPath: string;
		/** URL courante, pour le sélecteur de langue (même page dans l'autre langue). */
		url?: Pick<URL, 'pathname' | 'search' | 'hash'>;
		/** Nom de l'instance ; par défaut « Conventionist ». */
		siteName?: string;
		/** Entrées du menu, déjà filtrées selon les droits (`manageMenu(session.can)`). */
		menu?: ManageMenuItem[];
		/** Évènements du sélecteur d'évènement courant. */
		events?: ManageEvent[];
		/** Navigation interne (SvelteKit `goto`), injectée par la route pour garder ce composant testable. */
		navigate?: AdminConfig['navigate'];
		onlogout?: () => void;
		children?: Snippet;
	} = $props();

	let innerWidth = $state(typeof window === 'undefined' ? 1056 : window.innerWidth);

	const adminConfig: AdminConfig = $derived({
		...defaultAdminConfig(),
		defaultLocale: locale,
		rootUrl: localizePath(locale, '/manage'),
		// Sur téléphone, l'en-tête n'a la place que du nom de la zone (comme `Shell`).
		head: {
			brandName: innerWidth < 672 ? '' : (siteName ?? $_('common.appName')),
			appName: $_('common.zones.manage')
		},
		navigate
	});

	const path = $derived(splitLocale(currentPath).path);
	const active = $derived(activeRoute(menu, path));
	/** Seulement un évènement du sélecteur : `/manage/events/new` n'en désigne aucun. */
	const currentEvent = $derived.by(() => {
		const id = currentEventId(path);
		return events.some((event) => event.id === id) ? id : undefined;
	});

	const links = $derived(
		menu.map(
			(item) =>
				new UrlAction(item.label, localizePath(locale, item.route), item.icon, {
					// Une seule entrée active : celle que le socle a retenue (la plus précise).
					activeMatch: () => item.route === active,
					htmlAttributes: { 'data-testid': `menu-${item.route}` }
				})
		)
	);

	const location = $derived(url ?? new URL(currentPath, 'http://localhost'));

	// Trois dérivations séparées : changer de thème ne recrée QUE le bouton de thème (recréer les
	// autres leur ferait perdre focus et infobulle).
	const localeActions = $derived(
		LOCALES.filter((other) => other !== locale).map(
			(other) =>
				new UrlAction(`nav.locale.${other}`, switchLocalePath(location, other), Translate, {
					htmlAttributes: { lang: other, hreflang: other, 'data-testid': `locale-${other}` }
				})
		)
	);
	const themeAction = $derived(
		new CallbackAction(
			currentTheme.dark ? 'nav.theme.light' : 'nav.theme.dark',
			currentTheme.dark ? Light : Asleep,
			toggleTheme,
			{ htmlAttributes: { 'data-testid': 'theme-toggle' } }
		)
	);
	const accountMenu = $derived(
		new Submenu(
			'nav.account.menu',
			UserAvatar,
			[
				new UrlAction('nav.account.myAccount', localizePath(locale, '/account')),
				new UrlAction('nav.site.open', localizePath(locale, '/')),
				...(onlogout
					? [
							new CallbackAction('nav.account.logout', undefined, onlogout, {
								htmlAttributes: { 'data-testid': 'logout' }
							})
						]
					: [])
			],
			{ htmlAttributes: { 'data-testid': 'account-menu' } }
		)
	);
	const tools = $derived([...localeActions, themeAction, accountMenu]);

	$effect(() => {
		// Dans l'organisation, les retours passent par la modale et les notifications de SvelteAdmin.
		setFeedbackSink({
			notify: ({ kind, title, subtitle }) =>
				void pushNotification({
					kind,
					message: subtitle ? `${title} — ${subtitle}` : title,
					translated: true
				}),
			confirm: ({ title, message, danger }) =>
				requestConfirm({ title, message, danger, translated: true })
		});
		return () => setFeedbackSink(undefined);
	});

	$effect(() => {
		// Le lien d'évitement de SvelteAdmin n'est pas traduisible par une propriété : on le traduit ici.
		const label = $_('common.skipToContent');
		const skip = document.querySelector('.bx--skip-to-content');
		if (skip && skip.textContent !== label) skip.textContent = label;
		// … et sa cible doit pouvoir recevoir le focus, dans tous les navigateurs.
		document.getElementById('main-content')?.setAttribute('tabindex', '-1');
	});

	$effect(() => {
		// Mode pleine largeur demandé par la page (`<Page fullWidth>`).
		document.documentElement.toggleAttribute('data-manage-full-width', pageContext.fullWidth);
		return () => document.documentElement.removeAttribute('data-manage-full-width');
	});
</script>

<svelte:window bind:innerWidth />

<CarbonAdminLayout
	theme={currentTheme.current}
	{adminConfig}
	side_menu_links={links}
	top_right_menu_links={tools}
	{currentPath}
>
	<div class="manage-shell" data-testid="manage-layout" data-full-width={pageContext.fullWidth}>
		<StatusBanners />
		<div class="context-bar">
			<Breadcrumbs {locale} crumbs={pageContext.breadcrumb} />
			<EventSwitcher
				{events}
				current={currentEvent}
				onselect={(id) => void navigate?.(localizePath(locale, `/manage/events/${id}`))}
			/>
		</div>
		{@render children?.()}
	</div>
</CarbonAdminLayout>

<ReauthModal />

<style>
	.context-bar {
		display: flex;
		flex-wrap: wrap;
		gap: 0.5rem 1.5rem;
		align-items: center;
		justify-content: space-between;
		min-height: 1.5rem;
		margin-block: 0.5rem;
	}
	.manage-shell :global(.status-banners) {
		top: 3rem;
	}
	/*
	 * Téléphone : la barre d'icônes disparaît, le menu s'ouvre par le bouton de l'en-tête ; le fil
	 * d'Ariane se réduit à la page parente (le titre dit déjà où l'on est).
	 */
	@media (max-width: 41.98rem) {
		:global(.bx--side-nav--rail:not(.bx--side-nav--expanded)) {
			visibility: hidden;
			width: 0;
		}
		:global(.bx--header ~ .bx--side-nav ~ .bx--content) {
			/* Marge posée en ligne par Carbon : seule cette variable la change. */
			--ccs-side-nav-rail-margin: 0;

			padding: 1rem 0;
		}
		.context-bar :global(.bx--breadcrumb-item:not(:nth-last-child(2))) {
			display: none;
		}
		/* Un seul lien, vers la page parente : une flèche plutôt qu'un séparateur sans suite. */
		.context-bar :global(.bx--breadcrumb-item::after) {
			display: none;
		}
		.context-bar :global(.bx--breadcrumb-item::before) {
			margin-inline-end: 0.5rem;
			content: '←' / '';
		}
	}
	/* Pleine largeur : la grille Carbon ne borne plus le contenu. */
	:global(html[data-manage-full-width] .bx--content) {
		padding-inline: 0;
	}
	:global(html[data-manage-full-width] .bx--content > .bx--grid) {
		max-width: none;
		padding-inline: 1rem;
	}
</style>
