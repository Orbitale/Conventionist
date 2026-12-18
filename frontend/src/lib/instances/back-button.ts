/**
 * Bouton (ou geste) Retour d'Android : ferme d'abord ce qui est ouvert par-dessus la page, puis
 * revient à la page précédente, et quitte l'application depuis la première page de l'instance.
 */
import { exit, onBackButtonPress } from '@tauri-apps/api/app';
import { atHistoryFloor } from './instances.svelte.ts';

/** Fenêtre modale, puis menu latéral ouvert par son bouton. Rend vrai si quelque chose s'est fermé. */
export function closeOverlay(root: Document = document): boolean {
	const modals = root.querySelectorAll<HTMLElement>('.bx--modal.is-visible');
	const modal = modals[modals.length - 1];
	if (modal) {
		// Le même chemin que la touche Échap : la modale décide si elle peut se fermer.
		(modal.contains(root.activeElement) ? root.activeElement : modal)?.dispatchEvent(
			new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })
		);
		return true;
	}
	const menu = root.querySelector<HTMLElement>('.bx--header__menu-trigger');
	if (menu?.getAttribute('aria-expanded') === 'true' && menu.offsetParent !== null) {
		menu.click();
		return true;
	}
	return false;
}

export async function handleBackButton(): Promise<void> {
	await onBackButtonPress(({ canGoBack }) => {
		if (closeOverlay()) return;
		if (canGoBack && !atHistoryFloor()) history.back();
		else void exit(0);
	});
}
