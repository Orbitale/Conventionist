import { tokenFromHash } from '#lib/site/link-token.ts';

/**
 * Jeton d'un lien reçu par e-mail, collé par la personne (`https://…/fr/link/volunteering#token=…`).
 * Seul le fragment est lu ; l'adresse elle-même n'est jamais ouverte.
 */
export function tokenFromPastedLink(text: string): string | undefined {
	const hash = text.trim().indexOf('#');
	return hash === -1 ? undefined : tokenFromHash(text.trim().slice(hash));
}
