import { render, screen } from '@testing-library/svelte';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { api_call, ApiError } from '#lib/api.ts';
import { ADMIN, PUBLIC_EVENT } from '#lib/components/testing/fixtures.ts';
import { session } from '#lib/stores/session.svelte.ts';
import HomePage from './HomePage.svelte';

const target = vi.hoisted(() => ({ value: 'web' }));

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	get APP_TARGET() {
		return target.value;
	},
	api_call: vi.fn()
}));

describe('HomePage (PUB-002, LEGACY IndexControllerTest)', () => {
	beforeEach(() => {
		target.value = 'web';
		session.user = null;
		session.loaded = true;
		vi.mocked(api_call).mockReset();
		vi.mocked(api_call).mockResolvedValue([]);
	});

	it('shows the title and the account buttons to anonymous web visitors', async () => {
		render(HomePage);
		expect(screen.getByRole('heading', { level: 1, name: 'Conventionist' })).toBeInTheDocument();
		expect(screen.getByText(/aux petits oignons/)).toBeInTheDocument();
		expect(screen.getByRole('link', { name: 'Créer un compte' })).toHaveAttribute(
			'href',
			'/inscription'
		);
		expect(screen.getByRole('link', { name: 'Se connecter' })).toHaveAttribute(
			'href',
			'/connexion'
		);
		expect(await screen.findByText('Aucun évènement à venir pour le moment.')).toBeInTheDocument();
		expect(api_call).toHaveBeenCalledWith('list_public_events');
	});

	it('shows the backoffice button to logged-in users', () => {
		session.user = ADMIN;
		render(HomePage);
		expect(screen.getByRole('heading', { level: 1, name: 'Conventionist' })).toBeInTheDocument();
		expect(screen.getByRole('link', { name: 'Aller au tableau de bord' })).toHaveAttribute(
			'href',
			'/fr/admin'
		);
		expect(screen.queryByRole('link', { name: 'Se connecter' })).not.toBeInTheDocument();
	});

	it('has no account buttons in the local targets (AUTH-013)', () => {
		target.value = 'demo';
		render(HomePage);
		expect(screen.queryByRole('link', { name: 'Créer un compte' })).not.toBeInTheDocument();
		expect(screen.queryByRole('link', { name: 'Se connecter' })).not.toBeInTheDocument();
	});

	it('lists the upcoming events with an excerpt, the dates and the address', async () => {
		vi.mocked(api_call).mockResolvedValue([
			PUBLIC_EVENT,
			{
				...PUBLIC_EVENT,
				id: 'e2',
				name: 'Online',
				slug: 'online',
				venue_address: '',
				description: 'x'.repeat(200)
			}
		]);
		render(HomePage);
		expect(await screen.findByRole('heading', { name: 'Évènements à venir' })).toBeInTheDocument();
		const link = screen.getByRole('link', { name: /TDC 2025/ });
		expect(link).toHaveAttribute('href', '/evenement/tdc-2025');
		expect(link).toHaveTextContent('Une convention'); // tags stripped
		expect(link).not.toHaveTextContent('<p>');
		expect(link).toHaveTextContent('1 rue Haute, 43000, Le Puy');
		expect(link).toHaveTextContent(/10 avr\. 2026/);
		const online = screen.getByRole('link', { name: /Online/ });
		expect(online).toHaveTextContent('(…)'); // truncated to 150 characters
	});

	it('shows the backend error', async () => {
		vi.mocked(api_call).mockImplementation(async () => {
			throw new ApiError('network', 'errors.network', 0);
		});
		render(HomePage);
		expect(await screen.findByRole('alert')).toHaveTextContent('Le serveur est injoignable.');
	});
});
