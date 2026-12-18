<script lang="ts">
	/**
	 * Garde de modifications non enregistrées (FS P-4) : avant de quitter la page avec une saisie
	 * en cours, demande confirmation. La fermeture de l'onglet passe par la confirmation du
	 * navigateur ; un changement de langue de la même page ne perd rien et n'est pas bloqué.
	 */
	import { beforeNavigate, goto } from '$app/navigation';
	import { splitLocale, translate } from '#lib/i18n/index.ts';
	import { confirm } from '../feedback.svelte.ts';
	import { holdUnsaved } from './unsaved.ts';

	let { dirty }: { dirty: boolean } = $props();

	// La page n'est pas non plus rechargée de force si un autre onglet change de compte.
	$effect(() => (dirty ? holdUnsaved() : undefined));

	let leaving = false;

	function isLocaleSwitch(from: URL | undefined, to: URL | undefined): boolean {
		if (!from || !to) return false;
		const a = splitLocale(from.pathname);
		const b = splitLocale(to.pathname);
		return a.locale !== b.locale && a.path === b.path;
	}

	beforeNavigate((navigation) => {
		if (!dirty || leaving) return;
		if (navigation.type === 'leave' || navigation.willUnload) return;
		if (isLocaleSwitch(navigation.from?.url, navigation.to?.url)) return;
		// Même page, autres paramètres d'URL (tri, onglet) : le formulaire reste monté.
		if (navigation.from?.url.pathname === navigation.to?.url.pathname) return;

		navigation.cancel();
		const target = navigation.to?.url;
		const delta = navigation.type === 'popstate' ? navigation.delta : undefined;
		void confirm({
			title: translate('ui.unsaved.title'),
			message: translate('ui.unsaved.message'),
			danger: true,
			confirmLabel: translate('ui.unsaved.leave'),
			cancelLabel: translate('ui.unsaved.stay')
		}).then((leave) => {
			if (!leave) return;
			leaving = true;
			if (delta) history.go(delta);
			// eslint-disable-next-line svelte/no-navigation-without-resolve -- URL déjà résolue par le routeur
			else if (target) void goto(target.href);
		});
	});

	function onbeforeunload(event: BeforeUnloadEvent) {
		if (dirty && !leaving) event.preventDefault();
	}
</script>

<svelte:window {onbeforeunload} />
