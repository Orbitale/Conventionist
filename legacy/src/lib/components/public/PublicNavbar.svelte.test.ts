import { render, screen } from '@testing-library/svelte';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ADMIN } from '#lib/components/testing/fixtures.ts';
import { REMOTE_ACTIVE } from '#lib/components/testing/instances.ts';
import { instances } from '#lib/instances.svelte.ts';
import { session } from '#lib/stores/session.svelte.ts';
import PublicNavbar from './PublicNavbar.svelte';

const target = vi.hoisted(() => ({ value: 'web' }));

vi.mock('#lib/api.ts', async (importOriginal) => ({
	...(await importOriginal<typeof import('#lib/api.ts')>()),
	get APP_TARGET() {
		return target.value;
	},
	api_call: vi.fn()
}));
vi.mock('$app/state', () => ({
	page: { url: new URL('http://localhost/evenement/tdc-2025?x=1'), params: {} }
}));

async function renderNavbar() {
	render(PublicNavbar);
}

describe('PublicNavbar (D-4, OQ-025)', () => {
	beforeEach(() => {
		session.user = null;
		session.loaded = true;
		instances.state = null;
	});

	it('shows the account links to anonymous web visitors', async () => {
		target.value = 'web';
		await renderNavbar();
		expect(screen.getByRole('link', { name: /Se connecter/ })).toHaveAttribute(
			'href',
			'/connexion'
		);
		expect(screen.getByRole('link', { name: /Créer un compte/ })).toHaveAttribute(
			'href',
			'/inscription'
		);
		expect(screen.queryByRole('link', { name: /Administration/ })).not.toBeInTheDocument();
	});

	it('shows the backoffice link and sign out to logged-in web users', async () => {
		target.value = 'web';
		session.user = ADMIN;
		await renderNavbar();
		expect(screen.getByRole('link', { name: /Administration/ })).toHaveAttribute(
			'href',
			'/fr/admin'
		);
		expect(screen.getByRole('button', { name: /Se déconnecter/ })).toBeInTheDocument();
	});

	it('hides every account link in the local targets', async () => {
		target.value = 'tauri';
		session.user = ADMIN;
		await renderNavbar();
		expect(screen.getByRole('link', { name: /Administration/ })).toBeInTheDocument();
		expect(screen.queryByRole('button', { name: /Se déconnecter/ })).not.toBeInTheDocument();
		expect(screen.queryByRole('link', { name: /Se connecter/ })).not.toBeInTheDocument();
	});

	it('shows the account links and the instance switcher on a remote instance (docs/INSTANCES.md §5)', async () => {
		target.value = 'tauri';
		instances.state = REMOTE_ACTIVE;
		await renderNavbar();
		expect(screen.getByRole('link', { name: /Se connecter/ })).toHaveAttribute(
			'href',
			'/connexion'
		);
		expect(screen.getByRole('button', { name: 'Instance : Festival 2027' })).toBeInTheDocument();
	});
});
