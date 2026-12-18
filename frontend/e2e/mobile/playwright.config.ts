import { defineConfig } from '@playwright/test';

/**
 * Application Android sur émulateur (`make test-android`, voir `run.sh`). Les fichiers s'appellent
 * `*.android.ts` pour que la suite du site (`playwright.config.ts` à la racine) les ignore.
 * Un seul appareil : tout est joué à la suite.
 */
const apiPort = Number(process.env.API_PORT ?? 8100);

export default defineConfig({
	testDir: '.',
	testMatch: '**/*.android.ts',
	outputDir: `../../${process.env.TEST_RESULTS_DIR ?? 'test-results'}`,
	workers: 1,
	fullyParallel: false,
	forbidOnly: !!process.env.CI,
	retries: 0,
	timeout: 180_000,
	expect: { timeout: 20_000 },
	reporter: [['list']],
	webServer: {
		name: 'api',
		command: `php -d variables_order=EGPCS -S 127.0.0.1:${apiPort} -t public`,
		cwd: '../../../backend',
		env: { APP_ENV: 'test', APP_DEBUG: '0', PHP_CLI_SERVER_WORKERS: '4' },
		url: `http://127.0.0.1:${apiPort}/api/instance`,
		reuseExistingServer: false,
		stdout: 'ignore',
		stderr: 'ignore'
	}
});
