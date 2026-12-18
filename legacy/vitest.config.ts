import { svelteTesting } from '@testing-library/svelte/vite';
import { defineConfig, mergeConfig } from 'vitest/config';
import viteConfig from './vite.config.js';

export default mergeConfig(
	viteConfig,
	defineConfig({
		plugins: [svelteTesting()],
		test: {
			clearMocks: true,
			// `pnpm test:coverage`: the shared business logic is the point of interest (src/lib/backend).
			coverage: {
				provider: 'v8',
				include: ['src/lib/**/*.{ts,svelte}'],
				exclude: ['src/lib/**/*.test.ts', 'src/lib/**/testing.ts', 'src/lib/components/testing/**'],
				reporter: ['text-summary', 'text', 'html', 'json-summary'],
				reportsDirectory: './coverage'
			},
			projects: [
				{
					extends: true,
					clearScreen: true,
					test: {
						name: 'unit',
						environment: 'node',
						include: ['src/**/*.{test,spec}.{js,ts}', 'tests/**/*.{test,spec}.{js,ts}'],
						exclude: ['src/**/*.svelte.{test,spec}.{js,ts}']
					}
				},
				{
					extends: true,
					clearScreen: true,
					test: {
						name: 'component',
						environment: 'jsdom',
						include: ['src/**/*.svelte.{test,spec}.{js,ts}'],
						setupFiles: ['./src/vitest-setup.ts']
					}
				}
			]
		}
	})
);
