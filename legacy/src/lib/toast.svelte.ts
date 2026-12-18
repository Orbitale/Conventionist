export type ToastLevel = 'success' | 'danger' | 'warning' | 'info';

export interface Toast {
	id: number;
	level: ToastLevel;
	/** Already translated message. */
	message: string;
}

/** Flash messages (port of the legacy `addFlash()`), rendered by `Toasts.svelte`. */
export const toasts: Toast[] = $state([]);

let nextId = 1;

export const TOAST_DURATION_MS = 5000;

export function dismissToast(id: number): void {
	const index = toasts.findIndex((toast) => toast.id === id);
	if (index !== -1) {
		toasts.splice(index, 1);
	}
}

export function toast(message: string, level: ToastLevel = 'success'): number {
	const id = nextId++;
	toasts.push({ id, level, message });
	setTimeout(
		() => dismissToast(id),
		level === 'danger' || level === 'warning' ? TOAST_DURATION_MS * 2 : TOAST_DURATION_MS
	);
	return id;
}
