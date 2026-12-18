/**
 * Stack of the open modals (F-03, F-12). Every `Modal.svelte` registers itself while it is open:
 * - stacking: a newly opened modal gets the level of the topmost open modal + 1 (0 when none is
 *   open) and `z-index` `MODAL_BASE_Z + 10 level` (backdrop just below), so a modal opened from
 *   another one (a confirmation from the calendar modal) is always on top, above Bootstrap's sticky
 *   navbar (1020) and its own modals (1055), even after a lower modal closed while an upper one
 *   stayed open (N-08: the level is not the stack length, which would then collide);
 * - keyboard: one window listener sends Escape and Tab to the **topmost** modal only (Escape never
 *   closes two modals; Tab cycles inside the topmost one: focus trap);
 * - focus: the element focused before opening gets the focus back when the modal closes.
 */
export const MODAL_BASE_Z = 1055;

export interface ModalEntry {
	element: HTMLElement;
	onEscape: () => void;
	/** Focused before the modal opened, restored on close. */
	returnFocus: Element | null;
}

const stack: (ModalEntry & { level: number })[] = [];

const FOCUSABLE = [
	'a[href]',
	'button:not([disabled])',
	'input:not([disabled]):not([type="hidden"])',
	'select:not([disabled])',
	'textarea:not([disabled])',
	'[tabindex]:not([tabindex="-1"])'
].join(',');

export function focusableElements(container: HTMLElement): HTMLElement[] {
	return Array.from(container.querySelectorAll<HTMLElement>(FOCUSABLE)).filter(
		(element) => !element.hasAttribute('inert') && !element.closest('[inert]')
	);
}

function onKeydown(event: KeyboardEvent): void {
	const top = stack.at(-1);
	if (!top) {
		return;
	}
	if (event.key === 'Escape') {
		event.preventDefault();
		event.stopPropagation();
		top.onEscape();
		return;
	}
	if (event.key !== 'Tab') {
		return;
	}
	const focusable = focusableElements(top.element);
	if (focusable.length === 0) {
		event.preventDefault();
		top.element.focus();
		return;
	}
	const first = focusable[0];
	const last = focusable[focusable.length - 1];
	const active = document.activeElement;
	const inside = active instanceof Node && top.element.contains(active);
	if (event.shiftKey && (active === first || !inside)) {
		event.preventDefault();
		last.focus();
	} else if (!event.shiftKey && (active === last || !inside)) {
		event.preventDefault();
		first.focus();
	}
}

/** Registers an open modal; returns its stacking level (0 = first) and the close function. */
export function pushModal(entry: ModalEntry): { level: number; release: () => void } {
	if (stack.length === 0) {
		window.addEventListener('keydown', onKeydown, true);
		document.body.classList.add('modal-open', 'overflow-hidden');
	}
	const level = (stack.at(-1)?.level ?? -1) + 1;
	const registered = { ...entry, level };
	stack.push(registered);
	return {
		level,
		release: () => {
			const index = stack.indexOf(registered);
			if (index === -1) {
				return;
			}
			stack.splice(index, 1);
			if (stack.length === 0) {
				window.removeEventListener('keydown', onKeydown, true);
				document.body.classList.remove('modal-open', 'overflow-hidden');
			}
			const target = entry.returnFocus;
			if (target instanceof HTMLElement && target.isConnected) {
				target.focus();
			}
		}
	};
}

export function isTopModal(element: HTMLElement): boolean {
	return stack.at(-1)?.element === element;
}

export function openModalCount(): number {
	return stack.length;
}
