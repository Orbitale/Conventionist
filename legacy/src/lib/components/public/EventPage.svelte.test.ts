import { render, screen } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import { api_call, ApiError } from '#lib/api.ts';
import { PUBLIC_EVENT, publicActivity, publicSlot } from '#lib/components/testing/fixtures.ts';
import type { PublicEventView } from '#lib/types.ts';
import EventPage from './EventPage.svelte';

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	api_call: vi.fn()
}));

const VIEW: PublicEventView = {
	event: PUBLIC_EVENT,
	venue: {
		id: 'v1',
		name: 'CPC',
		address1: '1 rue Haute',
		address2: null,
		state: null,
		zip_code: '43000',
		city: 'Le Puy',
		country: 'FR',
		latitude: null,
		longitude: null,
		map_image: '/uploads/map.png',
		map_width: 800,
		map_height: 600
	},
	days: [
		{
			date: '2026-04-10',
			floors: [
				{
					id: 'f1',
					name: 'RDC',
					rooms: [
						{
							id: 'r1',
							name: 'Hall principal',
							time_slots: [
								publicSlot(),
								publicSlot({
									id: 'ts2',
									can_submit_activity: false,
									accepted_activity: publicActivity()
								})
							]
						}
					]
				}
			]
		},
		{ date: '2026-04-11', floors: [] }
	]
};

describe('EventPage (PUB-004, PUB-005)', () => {
	it('renders the days, floors, rooms and slot cards with their links', async () => {
		const user = userEvent.setup();
		vi.mocked(api_call).mockResolvedValue(VIEW);
		render(EventPage, { slug: 'tdc-2025' });

		expect(await screen.findByRole('heading', { level: 1, name: 'TDC 2025' })).toBeInTheDocument();
		expect(api_call).toHaveBeenCalledWith('get_public_event', { slug: 'tdc-2025' });
		expect(screen.getByRole('heading', { name: 'RDC' })).toBeInTheDocument();
		expect(screen.getByRole('heading', { name: 'Hall principal' })).toBeInTheDocument();
		expect(screen.getByRole('link', { name: /Proposer une animation/ })).toHaveAttribute(
			'href',
			'/inscription/creneau/ts1'
		);
		expect(screen.getByText('Visitor activity')).toBeInTheDocument();
		expect(screen.getByRole('link', { name: /S'inscrire à cette activité/ })).toHaveAttribute(
			'href',
			'/inscription/activite/sa1'
		);
		expect(screen.getByRole('img')).toHaveAttribute('src', '/uploads/map.png');

		// PUB-004 (SPEC D-5): tabs below `lg`, one column per day from `lg`, one DOM for both.
		const tabs = screen.getAllByRole('tab');
		expect(tabs).toHaveLength(2);
		expect(tabs[0].closest('ul')).toHaveClass('d-lg-none');
		const panels = screen.getAllByRole('tabpanel');
		expect(panels).toHaveLength(2);
		expect(panels[0]).toHaveClass('col-lg');
		expect(panels[0]).not.toHaveClass('d-none');
		expect(panels[1]).toHaveClass('d-none', 'd-lg-block');
		// Each column has its date heading (shown from `lg`); slot cards are rendered once.
		expect(screen.getAllByRole('heading', { level: 3 })).toHaveLength(2);
		expect(screen.getAllByText('Visitor activity')).toHaveLength(1);

		await user.click(tabs[1]);
		expect(tabs[1]).toHaveAttribute('aria-selected', 'true');
		expect(panels[1]).not.toHaveClass('d-none');
		expect(panels[0]).toHaveClass('d-none', 'd-lg-block');
		expect(panels[1]).toHaveTextContent('Aucun créneau');
	});

	it('offers to become a volunteer while applications are open (docs/VOLUNTEERS.md C.4)', async () => {
		const registration = (overrides: Record<string, unknown>) => ({
			event: PUBLIC_EVENT,
			is_open: true,
			teams: [],
			application_status: null,
			...overrides
		});
		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'get_public_event' ? VIEW : registration({})
		);
		const { unmount } = render(EventPage, { slug: 'tdc-2025' });
		expect(await screen.findByRole('link', { name: /Devenir bénévole/ })).toHaveAttribute(
			'href',
			'/fr/benevolat/tdc-2025'
		);
		expect(api_call).toHaveBeenCalledWith('get_volunteer_registration', { slug: 'tdc-2025' });
		unmount();

		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'get_public_event' ? VIEW : registration({ application_status: 'accepted' })
		);
		const second = render(EventPage, { slug: 'tdc-2025' });
		expect(await screen.findByRole('link', { name: /Mon bénévolat/ })).toHaveAttribute(
			'href',
			'/fr/benevolat/tdc-2025/mon-espace'
		);
		second.unmount();

		vi.mocked(api_call).mockImplementation(async (command) =>
			command === 'get_public_event' ? VIEW : registration({ is_open: false })
		);
		render(EventPage, { slug: 'tdc-2025' });
		expect(await screen.findByRole('heading', { level: 1, name: 'TDC 2025' })).toBeInTheDocument();
		expect(screen.queryByRole('link', { name: /Devenir bénévole/ })).toBeNull();
	});

	it('shows a not-found message for unpublished or unknown events', async () => {
		vi.mocked(api_call).mockRejectedValue(new ApiError('not_found', 'errors.not_found', 404));
		render(EventPage, { slug: 'nope' });
		expect(
			await screen.findByText("Cet évènement n'existe pas ou n'est pas publié.")
		).toBeInTheDocument();
	});
});
