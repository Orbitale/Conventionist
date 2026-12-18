import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { render } from 'vitest-browser-svelte';
import { page } from 'vitest/browser';
import { setupI18n } from '#lib/i18n/index.ts';
import {
	reportNetworkFailure,
	reportNetworkSuccess,
	resetNetworkForTests
} from './network.svelte.ts';
import OfflineBanner from './OfflineBanner.svelte';
import OfflineUnavailable from './OfflineUnavailable.svelte';
import { recordCacheHit, resetCacheUsage } from './usage.svelte.ts';

beforeEach(() => {
	resetNetworkForTests();
	resetCacheUsage();
	setupI18n('fr');
});
afterEach(() => resetNetworkForTests());

describe('bandeau hors ligne (FS HL-03, A11Y-06)', () => {
	it('en ligne : présent dans le DOM (région d’annonce), vide et invisible', async () => {
		await render(OfflineBanner);

		const banner = page.getByTestId('offline-banner');
		await expect.element(banner).toHaveAttribute('role', 'status');
		await expect.element(banner).toHaveAttribute('data-online', 'true');
		expect(banner.element().textContent?.trim()).toBe('');
		expect(banner.element().getBoundingClientRect().height).toBe(0);
	});

	it('hors ligne : dit que l’appareil n’est pas connecté, que les données peuvent être incomplètes et que les modifications sont désactivées', async () => {
		await render(OfflineBanner);

		reportNetworkFailure();

		const banner = page.getByTestId('offline-banner');
		await expect.element(banner).toBeVisible();
		await expect.poll(() => banner.query()?.textContent ?? '').toMatch(/n’est pas connecté/);
		await expect.poll(() => banner.query()?.textContent ?? '').toMatch(/incomplètes/);
		await expect
			.poll(() => banner.query()?.textContent ?? '')
			.toMatch(/modifications sont désactivées/);
		// L'explication reliée aux contrôles d'écriture désactivés (HL-04).
		expect(document.getElementById('offline-write-hint')?.textContent).toContain('désactivées');
		await expect.element(page.getByTestId('offline-data-date')).not.toBeInTheDocument();
	});

	it('donne la date la plus ancienne des données en cache affichées', async () => {
		await render(OfflineBanner);
		reportNetworkFailure();

		recordCacheHit(new Date(2027, 2, 27, 14, 5).getTime());
		recordCacheHit(new Date(2027, 2, 26, 9, 30).getTime());
		recordCacheHit(new Date(2027, 2, 28, 8, 0).getTime());

		const date = page.getByTestId('offline-data-date');
		await expect.poll(() => date.query()?.textContent ?? '').toMatch(/26 mars 2027/);
		await expect.poll(() => date.query()?.textContent ?? '').toMatch(/09:30/);
	});

	it('disparaît au retour en ligne', async () => {
		await render(OfflineBanner);
		reportNetworkFailure();
		await expect.element(page.getByTestId('offline-banner')).toBeVisible();

		reportNetworkSuccess();

		await expect.element(page.getByTestId('offline-banner')).toHaveAttribute('data-online', 'true');
		expect(page.getByTestId('offline-banner').element().textContent?.trim()).toBe('');
	});

	it('s’affiche en anglais', async () => {
		setupI18n('en');
		await render(OfflineBanner);
		reportNetworkFailure();

		await expect
			.poll(() => page.getByTestId('offline-banner').query()?.textContent ?? '')
			.toMatch(/not connected/);
		setupI18n('fr');
	});
});

describe('page non disponible hors ligne (FS HL-02)', () => {
	it('a un composant dédié, distinct d’une erreur', async () => {
		await render(OfflineUnavailable);

		const block = page.getByTestId('offline-unavailable');
		await expect.element(block).toBeVisible();
		await expect.poll(() => block.query()?.textContent ?? '').toMatch(/Non disponible hors ligne/);
	});
});
