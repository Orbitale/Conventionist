import { fireEvent, render, screen, waitFor, within } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { CalendarSelection } from '#lib/admin/calendar.ts';
import { _respond, confirm, confirmState } from '#lib/confirm.svelte.ts';
import { openModalCount } from '#lib/modal-stack.ts';
import CalendarModal from './calendar/CalendarModal.svelte';
import ConfirmModal from './ConfirmModal.svelte';

const SELECTION: CalendarSelection = {
	kind: 'activity',
	id: 'sa1',
	title: 'Concert',
	start: new Date(2026, 3, 10, 9),
	end: new Date(2026, 3, 10, 10),
	canBeValidated: true
};

function renderCalendarModal(selection: CalendarSelection | null = SELECTION) {
	const handlers = {
		onClose: vi.fn(),
		onAccept: vi.fn(),
		onReject: vi.fn(),
		onSaveSlot: vi.fn(),
		onRemoveSlot: vi.fn()
	};
	const result = render(CalendarModal, { selection, ...handlers });
	return { ...result, handlers };
}

const zIndexOf = (dialog: HTMLElement) => Number(dialog.style.zIndex);

describe('modal stacking and focus (F-03, F-12)', () => {
	afterEach(() => {
		if (confirmState.isOpen) {
			_respond(false);
		}
	});

	it('draws the confirmation above the calendar modal and the sticky navbar', async () => {
		render(ConfirmModal);
		renderCalendarModal();
		const calendar = screen.getByRole('dialog', { name: 'Activité' });
		void confirm('Accepter ?');
		const dialog = await screen.findByRole('dialog', { name: 'Confirmation' });
		expect(zIndexOf(dialog)).toBeGreaterThan(zIndexOf(calendar));
		expect(zIndexOf(calendar)).toBeGreaterThan(1020);
		expect(dialog).toHaveAccessibleDescription('Accepter ?');
	});

	it('closes only the topmost modal on Escape and gives the focus back', async () => {
		render(ConfirmModal);
		const { handlers } = renderCalendarModal();
		const calendar = screen.getByRole('dialog', { name: 'Activité' });
		const accept = within(calendar).getByRole('button', { name: /Accepter/ });
		accept.focus();
		const answer = confirm('Accepter ?');
		const dialog = await screen.findByRole('dialog', { name: 'Confirmation' });
		// Q-20: destructive by default, so Cancel has the focus.
		await waitFor(() =>
			expect(within(dialog).getByRole('button', { name: 'Annuler' })).toHaveFocus()
		);

		await fireEvent.keyDown(window, { key: 'Escape' });
		await expect(answer).resolves.toBe(false);
		await waitFor(() => expect(screen.queryByRole('dialog', { name: 'Confirmation' })).toBeNull());
		expect(handlers.onClose).not.toHaveBeenCalled();
		expect(accept).toHaveFocus();

		await fireEvent.keyDown(window, { key: 'Escape' });
		expect(handlers.onClose).toHaveBeenCalledOnce();
	});

	it('focuses the dialog on open, traps Tab and restores the focus on close', async () => {
		const user = userEvent.setup();
		const trigger = document.createElement('button');
		trigger.textContent = 'open';
		document.body.append(trigger);
		trigger.focus();

		const { rerender } = renderCalendarModal();
		const calendar = screen.getByRole('dialog', { name: 'Activité' });
		const close = within(calendar).getByRole('button', { name: 'Fermer' });
		expect(close).toHaveFocus();

		const view = within(calendar).getByRole('link', { name: 'Voir' });
		view.focus();
		await user.tab();
		expect(close).toHaveFocus();
		await user.tab({ shift: true });
		expect(view).toHaveFocus();

		await rerender({ selection: null });
		expect(openModalCount()).toBe(0);
		expect(trigger).toHaveFocus();
		trigger.remove();
	});
});
