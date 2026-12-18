/**
 * Forme de `src/site.config.ts` (docs/ARCHITECTURE.md §4.2, FS PUB-10) : ce que qui installe sa
 * propre instance peut régler sur le site public sans toucher au reste du code.
 */
import type { Locale } from '#lib/i18n/index.ts';

/** Texte par langue, ou clé de traduction (`nav.site.home`). */
export type SiteLabel = string | Record<Locale, string>;

export type SiteLink = {
	label: SiteLabel;
	/** Page du site : chemin sans préfixe de langue (`/a-propos`). */
	to?: string;
	/** Ou lien externe, en `https:` (affiché avec son hôte). */
	href?: string;
};

export type SiteConfig = {
	/** Nom affiché dans l'en-tête ; par défaut celui de l'instance (`GET /api/instance`). */
	name?: string;
	/** Logo : fichier de `static/` (`/logo.svg`). Par défaut, pas de logo. */
	logo?: { src: string; alt: string };
	/** Menu principal du site public. */
	menu: SiteLink[];
	/** Liens du pied de page (mentions légales, confidentialité, contact, partenaires…). */
	footer: SiteLink[];
};

export function defineSiteConfig(config: SiteConfig): SiteConfig {
	return config;
}

export function siteLabel(
	label: SiteLabel,
	locale: Locale,
	translate: (key: string) => string
): string {
	return typeof label === 'string' ? translate(label) : label[locale];
}
