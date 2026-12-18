import { defineConfig } from 'orval';

/**
 * Client d'API généré à partir de `openapi.json` (versionné, exporté par `make openapi-export`).
 * Sortie non versionnée, régénérée par `pnpm prepare` (docs/ARCHITECTURE.md §4.3).
 * Le nom de chaque fonction est l'`operationId` de l'opération.
 */
export default defineConfig({
	conventionist: {
		input: './openapi.json',
		output: {
			mode: 'tags-split',
			clean: true,
			target: './src/lib/api/generated/endpoints',
			schemas: './src/lib/api/generated/model',
			client: 'fetch',
			// Simulations MSW pour les tests de composants et le développement sans API.
			mock: true,
			// Un paramètre de chemin ne peut pas en sortir (`../`, `?`, `#`) ni viser une autre opération.
			urlEncodeParameters: true,
			override: {
				mutator: {
					path: './src/lib/api/http.ts',
					name: 'http'
				}
			}
		}
	}
});
