import { beforeEach, describe, expect, it } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import { createRawSnippet } from 'svelte';
import { setupI18n } from '#lib/i18n/index.ts';
import { resetNetworkForTests } from '#lib/offline/network.svelte.ts';
import { setPageContext } from '#lib/ui/page-context.svelte.ts';
import { initTheme } from '#lib/ui/theme.svelte.ts';
import ManageLayout from './ManageLayout.svelte';

const content = createRawSnippet(() => ({ render: () => '<h1>Contenu de la page</h1>' }));

beforeEach(() => {
	localStorage.clear();
	resetNetworkForTests();
	setupI18n('fr');
	initTheme();
});

describe('ManageLayout (SvelteAdmin, thème Carbon)', () => {
	it("affiche l'en-tête, le lien d'évitement traduit, le menu et le contenu de la page", async () => {
		await page.viewport(1280, 800);
		await render(ManageLayout, {
			locale: 'fr',
			currentPath: '/fr/manage/venues/12',
			url: new URL('http://localhost/fr/manage/venues/12?q=a#b'),
			menu: [
				{ label: 'common.zones.manage', route: '/manage', order: 0, exact: true },
				{ label: 'common.zones.account', route: '/manage/venues', order: 1 }
			],
			children: content
		});

		await expect.element(page.getByRole('banner').getByText('Conventionist')).toBeVisible();
		await expect.element(page.getByRole('link', { name: 'Aller au contenu' })).toBeInTheDocument();
		await expect.element(page.getByTestId('menu-/manage')).toHaveAttribute('href', '/fr/manage');
		await expect
			.element(page.getByTestId('menu-/manage/venues'))
			.toHaveAttribute('href', '/fr/manage/venues');
		await expect.element(page.getByRole('heading', { name: 'Contenu de la page' })).toBeVisible();
		expect(document.documentElement.getAttribute('theme')).toBe('white');
		// Changement de langue : même page, paramètres et ancre conservés.
		await expect
			.element(page.getByTestId('locale-en'))
			.toHaveAttribute('href', '/en/manage/venues/12?q=a#b');

		// Sur téléphone (320 px compris), l'en-tête ne garde que le nom de la zone.
		await page.viewport(320, 800);
		await expect
			.element(page.getByRole('banner').getByText('Conventionist'))
			.not.toBeInTheDocument();
		await expect.element(page.getByRole('banner').getByText('Organisation')).toBeVisible();
	});

	it('affiche le fil d’Ariane déclaré par la page et le bandeau hors ligne', async () => {
		// Sur téléphone, le fil d'Ariane se réduit à la page parente.
		await page.viewport(1280, 800);
		setPageContext({
			breadcrumb: [{ label: 'Lieux', to: '/manage/venues' }, { label: 'Salle des fêtes' }]
		});
		await render(ManageLayout, {
			locale: 'fr',
			currentPath: '/fr/manage/venues/12',
			children: content
		});

		const trail = page.getByRole('navigation', { name: 'Fil d’Ariane' });
		await expect
			.element(trail.getByRole('link', { name: 'Lieux' }))
			.toHaveAttribute('href', '/fr/manage/venues');
		await expect.element(trail.getByText('Salle des fêtes')).toBeVisible();

		await expect.element(page.getByTestId('offline-banner')).toHaveAttribute('data-online', 'true');
		resetNetworkForTests(false);
		await expect
			.element(page.getByTestId('offline-banner'))
			.toHaveAttribute('data-online', 'false');
	});
});
