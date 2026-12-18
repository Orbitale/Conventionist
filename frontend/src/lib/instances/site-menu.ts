/**
 * Menu et pied du site public dans l'application (FS MOB-01) : ceux du produit, jamais ceux de la
 * configuration du site d'une instance (`src/site.config.ts`).
 */
import { defineSiteConfig } from '#lib/ui/shell/site-config.ts';

export const appSiteConfig = defineSiteConfig({
	menu: [
		{ label: 'nav.site.home', to: '/' },
		{ label: 'public.recover.title', to: '/registrations' },
		{ label: 'mobile.nav.instances', to: '/instances' }
	],
	footer: [
		{ label: 'site.contact.title', to: '/contact' },
		{ label: 'site.legal.title', to: '/legal' },
		{ label: 'site.privacy.title', to: '/privacy' }
	]
});
