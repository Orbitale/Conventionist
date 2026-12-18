import { render, screen, waitFor } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { api_call } from '#lib/api.ts';
import { confirm } from '#lib/confirm.svelte.ts';
import { dataVersion } from '#lib/stores/demo-data.svelte.ts';
import type { DashboardData } from '#lib/types.ts';
import Dashboard from './Dashboard.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));

vi.mock('#lib/confirm.svelte.ts', () => ({ confirm: vi.fn() }));

const DATA: DashboardData = {
	events: 3,
	upcoming_events: 2,
	venues: 1,
	activities: 7,
	time_slots: 12,
	scheduled_activities: { created: 1, pending_review: 4, rejected: 0, accepted: 5 },
	users: null
};

describe('Dashboard (ADM-002, OQ-028)', () => {
	it('shows the three legacy cards with their counts', async () => {
		vi.mocked(api_call).mockResolvedValue(DATA);
		render(Dashboard);
		expect(api_call).toHaveBeenCalledWith('get_dashboard');
		const links = screen.getAllByRole('link').map((link) => link.getAttribute('href'));
		expect(links).toEqual(
			expect.arrayContaining([
				'/fr/admin/events/new',
				'/fr/admin/venues/list',
				'/fr/admin/time-slots/list'
			])
		);
		expect(await screen.findByText('12')).toBeInTheDocument();
		expect(screen.getByText(/Évènements à venir : 2/)).toBeInTheDocument();
		expect(screen.queryByText(/Utilisateurs/)).not.toBeInTheDocument();
	});

	it('hides the users counter outside the web target (Q-32)', async () => {
		vi.mocked(api_call).mockResolvedValue({ ...DATA, users: 5 });
		render(Dashboard);
		expect(await screen.findByText('12')).toBeInTheDocument();
		expect(screen.queryByText(/Utilisateurs/)).not.toBeInTheDocument();
	});

	it('resets the demo data after confirmation in the local targets (Q-31)', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue(DATA);
		vi.mocked(confirm).mockResolvedValueOnce(false).mockResolvedValueOnce(true);
		render(Dashboard);
		const button = screen.getByRole('button', { name: /Remplacer par les données de démo/ });
		await user.click(button);
		expect(api_call).not.toHaveBeenCalledWith('reset_demo_data');
		const version = dataVersion.value;
		await user.click(button);
		await waitFor(() => expect(api_call).toHaveBeenCalledWith('reset_demo_data'));
		expect(confirm).toHaveBeenLastCalledWith(expect.any(String), {
			variant: 'danger',
			confirmLabel: 'Réinitialiser les données de démo'
		});
		await waitFor(() => expect(dataVersion.value).toBe(version + 1));
	});
});
