import { render, screen, waitFor, within } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call, ApiError } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { EVENT } from '#lib/components/testing/fixtures.ts';
import { toasts } from '#lib/toast.svelte.ts';
import type { CalendarData } from '#lib/types.ts';
import CalendarPage from './CalendarPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));
vi.mock('#lib/confirm.svelte.ts', () => ({ confirm: vi.fn() }));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));
vi.mock('./EventCalendar.svelte', async () => ({
	default: (await import('#lib/components/testing/CalendarStub.svelte')).default
}));

const DATA: CalendarData = {
	event: EVENT,
	events: [
		{ id: 'e1', name: 'TDC 2025' },
		{ id: 'e2', name: 'Custom event' }
	],
	resources: [{ id: 'f1', title: 'RDC', extendedProps: { slot_type: 'floor' }, children: [] }],
	entries: [
		{
			id: 'sa1',
			resourceId: 'b1',
			title: 'Concert',
			start: '2026-04-10T09:00:00',
			end: '2026-04-10T10:00:00',
			color: '#ffc107',
			extendedProps: {
				type: 'activity',
				time_slot_id: 'ts1',
				state: 'pending_review',
				can_be_validated: true
			}
		},
		{
			id: 'ts2',
			resourceId: 'b1',
			title: '',
			start: '2026-04-10T11:00:00',
			end: '2026-04-10T12:00:00',
			color: '#000',
			extendedProps: { type: 'empty_slot', time_slot_id: 'ts2' }
		}
	],
	hours: ['09', '11'],
	filter_states: ['created', 'pending_review', 'rejected', 'accepted'],
	can_create_time_slots: true
};

const STATES = ['created', 'pending_review', 'rejected', 'accepted'] as const;

describe('CalendarPage (ADM-015..ADM-019)', () => {
	beforeEach(() => {
		toasts.splice(0);
		vi.mocked(api_call).mockReset();
		vi.mocked(confirm).mockReset();
		vi.mocked(goto).mockReset();
	});

	it('shows the event picker and the filters, and applies a filter', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue(DATA);
		render(CalendarPage, { eventId: 'e1', states: [...STATES] });

		expect(await screen.findByRole('link', { name: 'TDC 2025' })).toHaveClass('btn-primary');
		expect(screen.getByRole('link', { name: 'Custom event' })).toHaveAttribute(
			'href',
			'/fr/admin/calendar/e2'
		);
		expect(api_call).toHaveBeenCalledWith('get_calendar_data', {
			eventId: 'e1',
			states: [...STATES]
		});

		await user.click(screen.getByRole('checkbox', { name: /Rejetée/ }));
		await user.click(screen.getByRole('checkbox', { name: /Fraîchement créé/ }));
		await user.click(screen.getByRole('button', { name: /Appliquer les filtres/ }));
		expect(goto).toHaveBeenCalledWith('/fr/admin/calendar/e1?filter_state=pending_review,accepted');
	});

	it('accepts an activity from the modal after confirmation', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'accept_scheduled_activity' ? { id: 'sa1', activity_name: 'Concert' } : DATA
		);
		vi.mocked(confirm).mockResolvedValue(true);
		render(CalendarPage, { eventId: 'e1', states: [...STATES] });

		await user.click(await screen.findByRole('button', { name: 'entry Concert' }));
		const dialog = screen.getByRole('dialog');
		expect(within(dialog).getByRole('heading', { name: 'Concert' })).toBeInTheDocument();
		await user.click(within(dialog).getByRole('button', { name: /Accepter/ }));

		expect(confirm).toHaveBeenCalledWith('Accepter ce programme?', expect.anything());
		expect(api_call).toHaveBeenCalledWith('accept_scheduled_activity', {
			scheduledActivityId: 'sa1'
		});
		await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
		expect(toasts[0]).toMatchObject({ level: 'success' });
		// QUIRKS-2 N-05: the re-created calendar reopens on the day and scroll of the previous one.
		await waitFor(() =>
			expect(screen.getByTestId('calendar')).toHaveAttribute('data-restored', '2026-04-11@100')
		);
		expect(screen.getByTestId('calendar')).toHaveAttribute('data-free-label', 'Créneau libre');
	});

	it('reports a BR-013 conflict', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockImplementation(async (command) => {
			if (command === 'reject_scheduled_activity') {
				throw new ApiError('conflict', 'errors.schedule_already_accepted', 409);
			}
			return DATA;
		});
		vi.mocked(confirm).mockResolvedValue(true);
		render(CalendarPage, { eventId: 'e1', states: [...STATES] });
		await user.click(await screen.findByRole('button', { name: 'entry Concert' }));
		await user.click(screen.getByRole('button', { name: /Rejeter/ }));
		await waitFor(() => expect(toasts[0]).toMatchObject({ level: 'danger' }));
	});

	it('links an empty slot to the scheduling form (ADM-018)', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue(DATA);
		render(CalendarPage, { eventId: 'e1', states: [...STATES] });
		await user.click(await screen.findByRole('button', { name: 'entry ts2' }));
		expect(screen.getByRole('link', { name: /Programmer une activité/ })).toHaveAttribute(
			'href',
			'/fr/admin/scheduled-activities/new?slot_id=ts2'
		);
	});

	it('saves a slot drawn on a booth row with no second confirmation (ADM-017, Q-29)', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue(DATA);
		render(CalendarPage, { eventId: 'e1', states: [...STATES] });
		await user.click(await screen.findByRole('button', { name: 'draw slot' }));
		await user.click(
			within(screen.getByRole('dialog')).getByRole('button', { name: /Enregistrer/ })
		);
		expect(confirm).not.toHaveBeenCalled();
		expect(api_call).toHaveBeenCalledWith('create_time_slot_from_calendar', {
			eventId: 'e1',
			boothId: 'b1',
			startsAt: '2026-04-10T14:00:00',
			endsAt: '2026-04-10T15:30:00'
		});
		// Q-27: the calendar is reloaded and re-created, so that no draft is left behind.
		await waitFor(() =>
			expect(
				vi.mocked(api_call).mock.calls.filter(([c]) => c === 'get_calendar_data')
			).toHaveLength(2)
		);
		expect(toasts.map((t) => t.message)).toContain('Le créneau horaire a été créé !');
	});

	it('removes an unsaved draft without confirmation (Q-29)', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue(DATA);
		render(CalendarPage, { eventId: 'e1', states: [...STATES] });
		await user.click(await screen.findByRole('button', { name: 'draw slot' }));
		await user.click(within(screen.getByRole('dialog')).getByRole('button', { name: /Supprimer/ }));
		expect(confirm).not.toHaveBeenCalled();
		expect(screen.getByTestId('removed')).toHaveTextContent('{generated-1}');
		expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
	});

	it('links every activity to its page, even when it cannot be decided any more (Q-28)', async () => {
		const user = userEvent.setup();
		const decided: CalendarData = {
			...DATA,
			entries: [
				{
					...DATA.entries[0],
					extendedProps: { type: 'activity', time_slot_id: 'ts1', state: 'rejected' }
				}
			]
		};
		vi.mocked(api_call).mockResolvedValue(decided);
		render(CalendarPage, { eventId: 'e1', states: [...STATES] });
		await user.click(await screen.findByRole('button', { name: 'entry Concert' }));
		const dialog = screen.getByRole('dialog');
		expect(within(dialog).queryByRole('button', { name: /Accepter/ })).not.toBeInTheDocument();
		expect(within(dialog).getByRole('link', { name: /Voir/ })).toHaveAttribute(
			'href',
			'/fr/admin/scheduled-activities/view/sa1'
		);
	});

	it('creates a time slot with the form alternative to drawing (Q-30)', async () => {
		const user = userEvent.setup();
		const withBooth: CalendarData = {
			...DATA,
			resources: [
				{
					id: 'f1',
					title: 'RDC',
					extendedProps: { slot_type: 'floor' },
					children: [
						{
							id: 'r1',
							title: 'Hall',
							extendedProps: { slot_type: 'room' },
							children: [{ id: 'b1', title: 'Table 1', extendedProps: { slot_type: 'booth' } }]
						}
					]
				}
			]
		};
		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'create_time_slot_from_calendar' ? { id: 'ts9' } : withBooth
		);
		render(CalendarPage, { eventId: 'e1', states: [...STATES] });
		await user.click(await screen.findByText('Nouveau créneau horaire'));
		await user.selectOptions(screen.getByLabelText(/Stand/), 'RDC - Hall - Table 1');
		await user.click(screen.getByRole('button', { name: /Créer le créneau horaire/ }));
		expect(api_call).toHaveBeenCalledWith('create_time_slot_from_calendar', {
			eventId: 'e1',
			boothId: 'b1',
			startsAt: `${EVENT.starts_at.slice(0, 10)}T09:00:00`,
			endsAt: `${EVENT.starts_at.slice(0, 10)}T10:00:00`
		});
		await waitFor(() =>
			expect(toasts.map((t) => t.message)).toContain('Le créneau horaire a été créé !')
		);
	});

	it('goes back to the event picker when the event is not found', async () => {
		vi.mocked(api_call).mockRejectedValue(new ApiError('not_found', 'errors.not_found', 404));
		render(CalendarPage, { eventId: 'nope', states: [...STATES] });
		await waitFor(() => expect(goto).toHaveBeenCalledWith('/fr/admin/calendar', { replace: true }));
		expect(toasts[0]).toMatchObject({ level: 'warning', message: 'Évènement introuvable.' });
	});
});
