/** Jeton d'un lien signé : `#token=…` (SEC-17). Le fragment n'est jamais envoyé au serveur. */
export function tokenFromHash(hash: string): string | undefined {
	const token = new URLSearchParams(hash.replace(/^#/, '')).get('token')?.trim();
	return token ? token : undefined;
}

/** Le même fragment, vidé s'il porte un jeton : à appliquer avant de le recopier dans un lien. */
export function withoutToken(hash: string): string {
	return tokenFromHash(hash) === undefined ? hash : '';
}
