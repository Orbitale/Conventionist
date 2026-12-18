/**
 * Retour après connexion : chemin INTERNE uniquement (FS CPT-02, SEC-13).
 * `//hôte`, `/\hôte`, schémas, encodages équivalents et caractères de contrôle sont refusés.
 */
import { withoutToken } from '#lib/site/link-token.ts';

const BASE = 'https://interne.invalid';

function isPlainInternalPath(path: string): boolean {
	// Un seul `/` initial, jamais suivi de `/` ou `\` ; aucun `\` ni caractère de contrôle nulle part.
	// eslint-disable-next-line no-control-regex
	return /^\/(?![/\\])/.test(path) && !/[\\\u0000-\u001f\u007f]/.test(path);
}

/** Rend `raw` s'il désigne un chemin interne sûr, sinon `fallback`. */
export function safeReturnPath(raw: string | null | undefined, fallback: string): string {
	if (!raw) return fallback;

	// Le chemin et toutes ses formes décodées (double encodage compris) doivent rester internes.
	let candidate = raw;
	for (let depth = 0; depth < 4; depth += 1) {
		if (!isPlainInternalPath(candidate)) return fallback;
		let decoded: string;
		try {
			decoded = decodeURIComponent(candidate);
		} catch {
			return fallback;
		}
		if (decoded === candidate) break;
		candidate = decoded;
	}
	if (!isPlainInternalPath(candidate)) return fallback;

	let url: URL;
	try {
		url = new URL(raw, BASE);
	} catch {
		return fallback;
	}
	if (url.origin !== BASE || url.username !== '' || url.password !== '') return fallback;

	// La normalisation peut faire apparaître `//hôte` (`/a/..//hôte`) : le résultat est revérifié.
	const path = url.pathname + url.search + url.hash;
	return isPlainInternalPath(path) ? path : fallback;
}

/**
 * URL de la page de connexion qui ramènera à `returnTo`. Un jeton de lien signé n'y est jamais
 * recopié : du fragment, il passerait dans la requête, donc dans les journaux et le référent (SEC-13).
 */
export function loginPath(locale: string, returnTo?: string): string {
	const base = `/${locale}/account/login`;
	if (!returnTo) return base;
	const hash = returnTo.indexOf('#');
	const safe =
		hash === -1 ? returnTo : returnTo.slice(0, hash) + withoutToken(returnTo.slice(hash));
	return `${base}?returnTo=${encodeURIComponent(safe)}`;
}
