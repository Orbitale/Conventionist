import { defineConfig, devices } from '@playwright/test';

/**
 * Bout en bout (docs/ARCHITECTURE.md §5.1, §5.3) : le site statique construit, servi comme en
 * production (page de repli 200.html, `/api` sur la même origine), devant le backend réel en
 * environnement de test. Fichier partagé : modifié par le coordinateur seulement (§6.2).
 *
 * Ports et base dérivés de AGENT par le Makefile (`make e2e`) : jamais de port fixe. En lancement
 * direct, exporter API_PORT, PREVIEW_PORT et DATABASE_URL, ou utiliser les valeurs par défaut de
 * l'agent « main ». Le site doit être construit avant (`pnpm build`, fait par `make e2e`).
 */
const apiPort = Number(process.env.API_PORT ?? 8100);
const previewPort = Number(process.env.PREVIEW_PORT ?? 4200);
const baseURL = `http://127.0.0.1:${previewPort}`;

export default defineConfig({
	testDir: 'e2e',
	testMatch: '**/*.spec.ts',
	outputDir: process.env.TEST_RESULTS_DIR ?? 'test-results',
	fullyParallel: true,
	// Un quart des cœurs (la moitié par défaut) : la machine reste utilisable pendant une suite.
	workers: process.env.E2E_WORKERS
		? Number(process.env.E2E_WORKERS)
		: process.env.CI
			? '50%'
			: '25%',
	forbidOnly: !!process.env.CI,
	retries: process.env.CI ? 1 : 0,
	reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : [['list']],
	use: {
		baseURL,
		locale: 'fr-FR',
		timezoneId: 'Europe/Paris',
		trace: 'retain-on-failure',
		serviceWorkers: 'allow'
	},
	projects: [
		{ name: 'chromium-desktop', use: { ...devices['Desktop Chrome'] } },
		{ name: 'firefox-desktop', use: { ...devices['Desktop Firefox'] } },
		{ name: 'chromium-mobile', use: { ...devices['Pixel 7'] } },
		{ name: 'webkit-mobile', use: { ...devices['iPhone 14'] } }
	],
	webServer: [
		{
			name: 'api',
			command: `php -d variables_order=EGPCS -S 127.0.0.1:${apiPort} -t public`,
			cwd: '../backend',
			env: { APP_ENV: 'test', APP_DEBUG: '0', PHP_CLI_SERVER_WORKERS: '4' },
			url: `http://127.0.0.1:${apiPort}/api/instance`,
			reuseExistingServer: false,
			stdout: 'ignore',
			stderr: 'ignore'
		},
		{
			name: 'site',
			command: 'node scripts/serve-static.mjs',
			env: { PREVIEW_PORT: String(previewPort), API_URL: `http://127.0.0.1:${apiPort}` },
			url: `${baseURL}/200.html`,
			reuseExistingServer: false
		}
	]
});
