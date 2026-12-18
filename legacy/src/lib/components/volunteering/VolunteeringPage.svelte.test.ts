import { render, screen, waitFor, within } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { goto } from '$app/navigation';
import { api_call, ApiError } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { overview } from '#lib/components/testing/volunteering.ts';
import { toasts } from '#lib/toast.svelte.ts';
import type { VolunteeringOverview } from '#lib/types.ts';
import VolunteeringPage from './VolunteeringPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));
vi.mock('#lib/confirm.svelte.ts', () => ({ confirm: vi.fn() }));
vi.mock('$app/navigation', () => ({ goto: vi.fn() }));
vi.mock('./VolunteerCalendar.svelte', async () => ({
	default: (await import('#lib/components/testing/VolunteerCalendarStub.svelte')).default
}));

/** Answers the page's commands; `handlers` override or add commands. */
function backend(
	data: VolunteeringOverview = overview(),
	handlers: Record<string, (params: Record<string, unknown>) => unknown> = {}
) {
	vi.mocked(api_call).mockImplementation(async (command, params) => {
		if (handlers[command]) {
			return handlers[command]((params ?? {}) as Record<string, unknown>);
		}
		if (command === 'list_volunteering_events') {
			return [{ id: 'e1', name: 'TDC' }];
		}
		if (command === 'get_volunteering_overview') {
			return data;
		}
		return null;
	});
}

const calls = (command: string) =>
	vi.mocked(api_call).mock.calls.filter(([name]) => name === command);

describe('VolunteeringPage (docs/VOLUNTEERS.md C.4)', () => {
	beforeEach(() => {
		vi.mocked(api_call).mockReset();
		vi.mocked(confirm).mockReset();
		vi.mocked(goto).mockReset();
		toasts.splice(0);
	});

	it('shows the dashboard: fill rate, teams, understaffed shifts, unassigned volunteers (V-13)', async () => {
		backend();
		render(VolunteeringPage, { eventId: 'e1' });

		expect(await screen.findByRole('heading', { name: /TDC/, level: 2 })).toBeInTheDocument();
		expect(screen.getByText('33 %')).toBeInTheDocument();
		expect(screen.getByText('1 confirmés sur 3 nécessaires (4 places)')).toBeInTheDocument();
		const table = screen.getByRole('table');
		expect(within(table).getByRole('rowheader', { name: /Accueil/ })).toBeInTheDocument();
		expect(
			within(table).getByRole('progressbar', { name: 'Remplissage de Accueil' })
		).toHaveAttribute('aria-valuenow', '0');
		expect(within(table).getByText('1 en manque')).toBeInTheDocument();
		expect(
			screen.getByRole('heading', { name: 'Bénévoles acceptés sans créneau' })
		).toBeInTheDocument();
		expect(screen.getByText('Camille Martin')).toBeInTheDocument();
		expect(screen.getByRole('link', { name: /Formulaire public/ })).toHaveAttribute(
			'href',
			'/fr/benevolat/tdc'
		);
		expect(screen.getByRole('link', { name: /Équipes/ })).toHaveAttribute(
			'href',
			'/fr/admin/volunteer-teams/list?filters%5Bevent%5D=e1'
		);
	});

	it('accepts and rejects applications (V-08)', async () => {
		const user = userEvent.setup();
		backend(overview(), { set_volunteer_status: () => ({}) });
		render(VolunteeringPage, { eventId: 'e1' });

		await user.click(await screen.findByRole('tab', { name: /Candidatures/ }));
		await user.selectOptions(screen.getByLabelText('Statut'), 'pending');
		expect(screen.getAllByRole('row')).toHaveLength(2);
		await user.click(screen.getByRole('button', { name: 'Accepter la candidature de Tom Moreau' }));

		expect(calls('set_volunteer_status')[0][1]).toEqual({ volunteerId: 'v4', status: 'accepted' });
		await waitFor(() => expect(calls('get_volunteering_overview')).toHaveLength(2));
		expect(toasts.at(-1)?.message).toBe('La candidature de « Tom Moreau » a été acceptée.');
	});

	it('assigns from the planning, offering to force an unavailable volunteer (V-09)', async () => {
		const user = userEvent.setup();
		const assign = vi
			.fn()
			.mockRejectedValueOnce(new ApiError('conflict', 'errors.volunteer_unavailable', 409))
			.mockResolvedValueOnce({ id: 'a9' });
		backend(overview(), { assign_volunteer: assign });
		render(VolunteeringPage, { eventId: 'e1' });

		await user.click(await screen.findByRole('tab', { name: 'Planning' }));
		expect(screen.getByTestId('volunteer-calendar')).toBeInTheDocument();
		await user.click(screen.getByRole('button', { name: 'Ouvrir le créneau « Billetterie »' }));
		const dialog = screen.getByRole('dialog');
		expect(
			within(dialog).getByText("Personne n'est encore affecté à ce créneau.")
		).toBeInTheDocument();

		const select = within(dialog).getByLabelText('Affecter un bénévole');
		expect(
			within(select)
				.getAllByRole('option')
				.map((option) => option.textContent)
		).toEqual([
			'Choisissez un bénévole…',
			'Camille Martin (équipe souhaitée, hors disponibilités)',
			'Lucas Bernard',
			'Nina Durand'
		]);
		await user.selectOptions(select, 'v1');
		await user.click(within(dialog).getByRole('button', { name: /^Affecter$/ }));

		expect(assign).toHaveBeenLastCalledWith({ shiftId: 's1', volunteerId: 'v1', force: false });
		expect(
			await within(dialog).findByText(
				'Ce créneau est en dehors des disponibilités déclarées par le bénévole.'
			)
		).toBeInTheDocument();
		await user.click(within(dialog).getByRole('button', { name: 'Affecter quand même' }));

		expect(assign).toHaveBeenLastCalledWith({ shiftId: 's1', volunteerId: 'v1', force: true });
		await waitFor(() => expect(toasts.at(-1)?.message).toBe('Le bénévole a été affecté.'));
	});

	it('shows other refusals without the force button', async () => {
		const user = userEvent.setup();
		backend(overview(), {
			assign_volunteer: () => {
				throw new ApiError('conflict', 'errors.volunteer_overlap', 409);
			}
		});
		render(VolunteeringPage, { eventId: 'e1' });

		await user.click(await screen.findByRole('tab', { name: 'Planning' }));
		await user.click(screen.getByRole('button', { name: 'calendar Billetterie' }));
		const dialog = screen.getByRole('dialog');
		await user.selectOptions(within(dialog).getByLabelText('Affecter un bénévole'), 'v2');
		await user.click(within(dialog).getByRole('button', { name: /^Affecter$/ }));

		expect(
			await within(dialog).findByText(
				'Ce bénévole est déjà affecté à un autre créneau au même moment.'
			)
		).toBeInTheDocument();
		expect(within(dialog).queryByRole('button', { name: 'Affecter quand même' })).toBeNull();
	});

	it('checks volunteers in and removes them (V-11, V-12)', async () => {
		const user = userEvent.setup();
		vi.mocked(confirm).mockResolvedValue(true);
		backend(overview(), { check_in_volunteer: () => ({}), unassign_volunteer: () => null });
		render(VolunteeringPage, { eventId: 'e1' });

		await user.click(await screen.findByRole('tab', { name: 'Planning' }));
		await user.click(screen.getByRole('button', { name: 'Ouvrir le créneau « Buvette »' }));
		const dialog = screen.getByRole('dialog');
		const items = within(dialog).getAllByRole('listitem');
		expect(items).toHaveLength(2);
		// The waitlisted volunteer cannot be checked in.
		expect(within(items[1]).queryByRole('button', { name: /Arrivée/ })).toBeNull();
		await user.click(within(items[0]).getByRole('button', { name: /Arrivée/ }));
		expect(calls('check_in_volunteer')[0][1]).toEqual({ assignmentId: 'a1' });

		await user.click(within(items[1]).getByRole('button', { name: /Retirer/ }));
		expect(confirm).toHaveBeenCalledWith('Retirer « Nina Durand » de ce créneau ?');
		expect(calls('unassign_volunteer')[0][1]).toEqual({ assignmentId: 'a2' });
	});

	it('is read-only on the teams the user does not lead', async () => {
		const user = userEvent.setup();
		backend(overview({ can_manage: false, managed_team_ids: ['t1'] }));
		render(VolunteeringPage, { eventId: 'e1' });

		await user.click(await screen.findByRole('tab', { name: 'Planning' }));
		expect(screen.getByRole('button', { name: 'Ouvrir le créneau « Buvette »' })).toHaveTextContent(
			'Voir'
		);
		await user.click(screen.getByRole('button', { name: 'Ouvrir le créneau « Buvette »' }));
		const dialog = screen.getByRole('dialog');
		expect(within(dialog).queryByLabelText('Affecter un bénévole')).toBeNull();
		expect(within(dialog).queryByRole('button', { name: /Arrivée/ })).toBeNull();
		// The header cross and the footer button both close the dialog.
		await user.click(within(dialog).getAllByRole('button', { name: 'Fermer' })[1]);

		await user.click(screen.getByRole('tab', { name: /Candidatures/ }));
		expect(screen.queryByRole('button', { name: /Accepter/ })).toBeNull();
	});

	it('exports CSV files in the browser (V-16)', async () => {
		const user = userEvent.setup();
		const createObjectURL = vi.fn(() => 'blob:csv');
		const revokeObjectURL = vi.fn();
		Object.assign(URL, { createObjectURL, revokeObjectURL });
		const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
		backend();
		render(VolunteeringPage, { eventId: 'e1' });

		await user.click(await screen.findByRole('tab', { name: 'Exports' }));
		await user.click(
			screen.getByRole('button', { name: /Planning \(une ligne par affectation\)/ })
		);

		expect(createObjectURL).toHaveBeenCalledWith(expect.any(Blob));
		const anchor = click.mock.contexts[0] as HTMLAnchorElement;
		expect(anchor.download).toBe('volunteers-tdc-planning.csv');
		click.mockRestore();
	});

	it('goes back to the event list for an unknown event', async () => {
		backend(overview(), {
			get_volunteering_overview: () => {
				throw new ApiError('not_found', 'errors.not_found', 404);
			}
		});
		render(VolunteeringPage, { eventId: 'nope' });

		await waitFor(() =>
			expect(goto).toHaveBeenCalledWith('/fr/admin/volunteering', { replace: true })
		);
	});
});
