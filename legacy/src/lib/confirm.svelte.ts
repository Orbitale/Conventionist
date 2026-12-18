/**
 * `danger`: destructive action (delete, reject, discard...): red confirm button, initial focus on
 * Cancel so that a stray Enter does not confirm (Q-20). `primary`: harmless action, focus on the
 * confirm button.
 */
export type ConfirmVariant = 'danger' | 'primary';

export interface ConfirmOptions {
	variant?: ConfirmVariant;
	/** Already translated label of the confirm button (default: "Confirm"). */
	confirmLabel?: string;
	/** Already translated lines listed under the message (e.g. the items affected, Q-24). */
	details?: string[];
}

type ConfirmState = {
	isOpen: boolean;
	message: string;
	variant: ConfirmVariant;
	confirmLabel: string | null;
	details: string[];
	resolve: ((value: boolean) => void) | null;
};

export const confirmState: ConfirmState = $state({
	isOpen: false,
	message: '',
	variant: 'danger',
	confirmLabel: null,
	details: [],
	resolve: null
});

export function confirm(message: string, options: ConfirmOptions = {}): Promise<boolean> {
	// A confirmation still open (should not happen: the dialog is modal) is cancelled.
	confirmState.resolve?.(false);
	return new Promise((resolve) => {
		confirmState.message = message;
		confirmState.variant = options.variant ?? 'danger';
		confirmState.confirmLabel = options.confirmLabel ?? null;
		confirmState.details = options.details ?? [];
		confirmState.resolve = resolve;
		confirmState.isOpen = true;
	});
}

export function _respond(value: boolean) {
	const resolve = confirmState.resolve;
	confirmState.isOpen = false;
	confirmState.message = '';
	confirmState.details = [];
	confirmState.resolve = null;
	resolve?.(value);
}
