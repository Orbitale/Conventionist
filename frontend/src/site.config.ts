/**
 * Configuration du site public de CETTE instance (docs/ARCHITECTURE.md §4.2, FS PUB-10).
 *
 * Pour ajouter une page propre à votre association : créez un dossier de route dans
 * `src/routes/[locale=locale]/(site)/(custom)/` (par exemple `a-propos/+page.svelte`), puis
 * ajoutez son entrée au menu ci-dessous. Les mises à jour de Conventionist ne touchent ni à ce
 * fichier ni au dossier `(custom)/`. L'application mobile n'embarque ni l'un ni l'autre.
 *
 * Guide complet : docs/CUSTOMIZING.md. Page d'exemple à copier : `src/lib/site/example/a-propos/`.
 *
 * Rappel de sécurité (SEC-08) : tout script tiers ajouté au site accède aux sessions.
 */
import { defineSiteConfig } from '#lib/ui/shell/site-config.ts';

export default defineSiteConfig({
	menu: [
		{ label: 'nav.site.home', to: '/' },
		{ label: 'public.recover.title', to: '/registrations' }
		// { label: { fr: 'À propos', en: 'About' }, to: '/a-propos' },
	],
	footer: [
		{ label: 'site.contact.title', to: '/contact' },
		{ label: 'site.legal.title', to: '/legal' },
		{ label: 'site.privacy.title', to: '/privacy' }
		// { label: { fr: 'Notre association', en: 'Our association' }, href: 'https://asso.example' },
	]
});
