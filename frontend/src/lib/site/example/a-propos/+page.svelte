<script lang="ts">
	/**
	 * PAGE D'EXEMPLE d'une instance (docs/CUSTOMIZING.md). Copiez ce dossier dans
	 * `src/routes/[locale=locale]/(site)/(custom)/`, puis ajoutez la page au menu de
	 * `src/site.config.ts`. Elle répond alors à `/fr/a-propos` et `/en/a-propos`.
	 */
	import { locale } from 'svelte-i18n';
	import AppLink from '#lib/ui/AppLink.svelte';
	import Page from '#lib/ui/Page.svelte';

	// Vos textes, dans chaque langue du site.
	const texts = {
		fr: {
			title: 'À propos de notre association',
			who: 'Qui sommes-nous ?',
			text: 'Nous organisons chaque année un festival de jeux ouvert à toutes et à tous.',
			events: 'Voir nos évènements'
		},
		en: {
			title: 'About our association',
			who: 'Who are we?',
			text: 'Every year we run a games festival open to everyone.',
			events: 'See our events'
		}
	};
	const text = $derived($locale === 'en' ? texts.en : texts.fr);
</script>

<Page title={text.title}>
	<h2>{text.who}</h2>
	<p>{text.text}</p>
	<!-- « AppLink » ajoute la langue à l'adresse : écrivez « / », pas « /fr ». -->
	<p><AppLink to="/" class="bx--link">{text.events}</AppLink></p>
</Page>

<style>
	h2 {
		margin-bottom: 0.5rem;
		font-size: 1.25rem;
	}
	p {
		max-width: 44rem;
		margin-bottom: 1rem;
	}
</style>
