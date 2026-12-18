/**
 * Enregistrement d'un fichier produit par l'API (PDF, PNG, CSV) — FS MOB-05.
 *
 * Dans le navigateur : un téléchargement. Dans l'application mobile : la feuille de partage du
 * système, par un service natif (chantiers M1a / M1b), installé par `setFileSaver()`.
 */
import { withoutInvisible } from '#lib/i18n/invisible.ts';

export type FileSaver = (blob: Blob, filename: string) => Promise<void>;

/** Retire tout ce qui pourrait sortir le fichier de son dossier ou tromper sur son type. */
export function safeFilename(filename: string): string {
	const cleaned = withoutInvisible(filename)
		.replace(/[\\/:*?"<>|]/g, '-')
		.replace(/^\.+/, '')
		.trim();
	return cleaned === '' ? 'conventionist' : cleaned.slice(0, 120);
}

const browserFileSaver: FileSaver = async (blob, filename) => {
	const url = URL.createObjectURL(blob);
	const link = document.createElement('a');
	link.href = url;
	link.download = filename;
	link.hidden = true;
	document.body.append(link);
	link.click();
	link.remove();
	// Le navigateur a pris sa référence : on libère la nôtre au tour suivant.
	setTimeout(() => URL.revokeObjectURL(url), 0);
};

let saver: FileSaver = browserFileSaver;

/** Point d'extension Tauri (et tests). `undefined` rétablit le téléchargement du navigateur. */
export function setFileSaver(next: FileSaver | undefined): void {
	saver = next ?? browserFileSaver;
}

/** Enregistre (navigateur) ou partage (application) un fichier reçu de l'API. */
export function saveFile(blob: Blob, filename: string): Promise<void> {
	return saver(blob, safeFilename(filename));
}
