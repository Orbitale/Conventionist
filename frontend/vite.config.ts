import adapter from '@sveltejs/adapter-static';
import { sveltekit } from '@sveltejs/kit/vite';
import { playwright } from '@vitest/browser-playwright';
import type { Plugin } from 'vite';
import { defineConfig } from 'vitest/config';

// Ports dérivés de la variable AGENT par le Makefile (docs/ARCHITECTURE.md §6.2) : jamais de port fixe.
const devPort = Number(process.env.VITE_PORT ?? 5200);
const apiUrl = process.env.API_URL ?? 'http://127.0.0.1:8100';
// Variante « site et API sur deux origines » (ARCHITECTURE §3.6) : origine de l'API ajoutée à la CSP
// à la construction, par exemple CSP_API_ORIGIN=https://api.asso.example. Vide = origine unique.
const apiOrigin = (
	process.env.CSP_API_ORIGIN ? [process.env.CSP_API_ORIGIN] : []
) as `https://${string}.${string}`[];

// `make e2e` construit dans un dossier par agent (`.agents/<agent>/`) : plusieurs constructions peuvent
// tourner en même temps dans le même arbre. Sans ces variables : `build/` et `.svelte-kit/`.
const buildDir = process.env.BUILD_DIR ?? 'build';
const kitDir = process.env.SVELTE_KIT_DIR ?? '.svelte-kit';

/**
 * Les feuilles de style précompilées de Carbon déclarent IBM Plex par des `@font-face` pointant vers
 * un CDN tiers (1.www.s81c.com). On les retire : aucune ressource tierce (CSP `font-src 'self'`,
 * SEC-08), aucune fuite d'adresse vers un tiers, et un site utilisable hors ligne. La police est
 * servie par le site lui-même (`@fontsource/ibm-plex-*`, importée dans `src/routes/+layout.svelte`).
 */
function carbonWithoutRemoteFonts(): Plugin {
	return {
		name: 'conventionist:carbon-without-remote-fonts',
		enforce: 'pre',
		transform(code, id) {
			if (!/carbon-components-svelte\/css\/[^/]+\.css(\?|$)/.test(id)) return null;
			const stripped = code.replace(/@font-face\s*\{[^}]*\}/g, '');
			if (/https?:\/\/[^)'"\s]*\.(woff2?|ttf|otf)/.test(stripped)) {
				this.error(
					`Police distante restante dans ${id} : le retrait des @font-face de Carbon est à revoir.`
				);
			}
			return { code: stripped, map: null };
		}
	};
}

/**
 * La vitrine du socle (`/manage/_kit`) n'existe qu'en développement et dans les constructions de test
 * (`make e2e`, dossier `.agents/`), jamais dans le site publié.
 */
function kitPage(): Plugin {
	return {
		name: 'conventionist:kit-page',
		config: (_config, { command }) => ({
			define: { __KIT_PAGE__: command === 'serve' || buildDir.startsWith('.agents/') }
		})
	};
}

export default defineConfig({
	plugins: [
		kitPage(),
		carbonWithoutRemoteFonts(),
		sveltekit({
			// Site statique : application monopage, page de repli 200.html (ARCHITECTURE §4.1).
			adapter: adapter({ pages: buildDir, assets: buildDir, fallback: '200.html', strict: true }),
			outDir: kitDir,
			compilerOptions: {
				// Runes partout dans le projet ; les bibliothèques gardent leur mode.
				runes: ({ filename }) =>
					filename.split(/[/\\]/).includes('node_modules') ? undefined : true
			},
			// Le service worker est enregistré à la main (src/lib/offline/service-worker.ts), jamais dans Tauri.
			serviceWorker: { register: false },
			// CSP de référence : docs/SECURITY.md SEC-08. `frame-ancestors` ne peut pas figurer dans une
			// balise <meta> : il est posé en en-tête par le serveur (docker/php/Caddyfile).
			csp: {
				mode: 'hash',
				directives: {
					'default-src': ['self'],
					'script-src': ['self'],
					// Carbon et le calendrier posent des styles en ligne (ARCHITECTURE §4.4).
					'style-src': ['self', 'unsafe-inline'],
					'img-src': ['self', 'data:', 'blob:', ...apiOrigin],
					'font-src': ['self'],
					'connect-src': ['self', ...apiOrigin],
					'object-src': ['none'],
					'base-uri': ['none'],
					'form-action': ['self']
				}
			}
		})
	],
	server: {
		port: devPort,
		strictPort: true,
		// En développement, même origine que l'API grâce au mandataire.
		proxy: { '/api': { target: apiUrl, changeOrigin: false } }
	},
	test: {
		expect: { requireAssertions: true },
		projects: [
			{
				extends: './vite.config.ts',
				test: {
					name: 'browser',
					browser: {
						enabled: true,
						headless: true,
						provider: playwright(),
						instances: [{ browser: 'chromium' }]
					},
					include: ['src/**/*.svelte.{test,spec}.ts']
				}
			},
			{
				extends: './vite.config.ts',
				test: {
					name: 'node',
					environment: 'node',
					include: ['src/**/*.{test,spec}.ts'],
					exclude: ['src/**/*.svelte.{test,spec}.ts']
				}
			}
		]
	}
});
