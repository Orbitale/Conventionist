import { render, screen } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { toast, toasts, TOAST_DURATION_MS } from '#lib/toast.svelte.ts';
import Toasts from './Toasts.svelte';

describe('Toasts', () => {
	afterEach(() => {
		toasts.splice(0);
		vi.useRealTimers();
	});

	it('shows messages and closes them on click', async () => {
		const user = userEvent.setup();
		render(Toasts);
		toast('Enregistré !');
		expect(await screen.findByRole('status')).toHaveTextContent('Enregistré !');
		await user.click(screen.getByRole('button', { name: 'Fermer' }));
		// F-23: the live region stays, empty.
		expect(screen.getByRole('status').textContent?.trim()).toBe('');
	});

	it('uses an alert role for errors and dismisses messages after a delay', async () => {
		vi.useFakeTimers();
		render(Toasts);
		toast('Erreur', 'danger');
		await vi.advanceTimersByTimeAsync(0);
		expect(screen.getByRole('alert')).toHaveTextContent('Erreur');
		await vi.advanceTimersByTimeAsync(TOAST_DURATION_MS * 2);
		expect(screen.getByRole('alert').textContent?.trim()).toBe('');
	});
});
