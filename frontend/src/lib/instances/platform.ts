/**
 * Où tourne l'interface : navigateur, ou application (vue web de Tauri). Sans dépendance : importé
 * aussi par le site web, où tout ce qui suit vaut « non ».
 */
export function isTauri(): boolean {
	return typeof window !== 'undefined' && '__TAURI_INTERNALS__' in window;
}

/** Application Android : feuille de partage, bouton Retour. */
export function isAndroidApp(): boolean {
	return isTauri() && /\bAndroid\b/.test(navigator.userAgent);
}
