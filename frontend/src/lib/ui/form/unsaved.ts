/**
 * Saisies en cours sur la page : consulté avant de la recharger de force, quand un autre onglet a
 * changé de compte ou que la session a pris fin.
 *
 * Deux sources : les formulaires qui connaissent leur état (`Form`, `UnsavedGuard`), et, pour tous
 * les autres, le simple fait d'avoir tapé quelque chose dans la page depuis qu'elle est ouverte. Dans
 * le doute, la page est gardée.
 */
let held = 0;
let typedOn: string | undefined;

const currentPath = () => globalThis.location?.pathname;

export function hasUnsaved(): boolean {
	return held > 0 || (typedOn !== undefined && typedOn === currentPath());
}

/** Signale une saisie en cours ; rend la fonction qui la retire. */
export function holdUnsaved(): () => void {
	held += 1;
	let active = true;
	return () => {
		if (active) held -= 1;
		active = false;
	};
}

/** Retient toute frappe, sauf dans un champ de recherche. */
export function watchTyping(signal: AbortSignal): void {
	document.addEventListener(
		'input',
		({ target }) => {
			if (target instanceof HTMLInputElement && target.type === 'search') return;
			typedOn = currentPath();
		},
		{ signal, capture: true }
	);
}

/** Page neuve après un changement de session : plus rien n'y est en cours. */
export function forgetTyping(): void {
	typedOn = undefined;
}
