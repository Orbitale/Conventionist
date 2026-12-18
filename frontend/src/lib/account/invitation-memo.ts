/**
 * Jeton d'une invitation ouverte sans session (ROL-04) : gardé dans CET onglet le temps de se
 * connecter ou de créer un compte, jamais dans l'adresse. Effacé dès qu'il a servi.
 */
const KEY = 'conventionist:invitation';

export function rememberInvitation(token: string): void {
	try {
		sessionStorage.setItem(KEY, token);
	} catch {
		// Stockage indisponible : la personne rouvrira le lien de l'e-mail.
	}
}

export function rememberedInvitation(): string | undefined {
	try {
		return sessionStorage.getItem(KEY) ?? undefined;
	} catch {
		return undefined;
	}
}

export function forgetInvitation(): void {
	try {
		sessionStorage.removeItem(KEY);
	} catch {
		// Rien à effacer.
	}
}
