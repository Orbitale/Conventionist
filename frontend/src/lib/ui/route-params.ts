/**
 * Contrôle des paramètres de route, commun à toutes les pages : SvelteKit les décode, donc
 * `/fr/account/activities/..%2Fvenues%2F42` donnerait `../venues/42` à la page, et à l'API.
 *
 * Tout paramètre est un identifiant (UUID), sauf ceux nommés ici : une page ajoutée plus tard est
 * protégée sans rien faire.
 */
const UUID = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;
const OTHERS: Record<string, RegExp> = {
	locale: /^[a-z]{2}$/,
	slug: /^[a-z0-9]+(?:-[a-z0-9]+)*$/i
};

export function validRouteParams(params: Record<string, string | undefined>): boolean {
	return Object.entries(params).every(
		([name, value]) => value === undefined || (OTHERS[name] ?? UUID).test(value)
	);
}
