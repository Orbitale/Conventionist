/**
 * Pages écartées du parcours d'accessibilité `e2e/a11y-routes.spec.ts`, avec leur justification
 * (FS A11Y-09). Clé : dossier de la page sous `src/routes/[locale=locale]`, groupes retirés.
 */
export const EXCLUDED_ROUTES: Record<string, string> = {
	'/instances':
		'Propre à l’application mobile : le site web n’a qu’une instance. Vérifiée par e2e/mobile.',
	'/manage/_kit':
		'Vitrine des composants, absente du site publié. Vérifiée par e2e/shell.spec.ts sur données simulées.'
};
