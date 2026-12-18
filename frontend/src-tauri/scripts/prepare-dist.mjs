#!/usr/bin/env node
// Prépare les fichiers embarqués dans l'application à partir de la construction statique du site
// (`frontend/build`, jamais modifiée ici) → `frontend/src-tauri/dist` (ignoré par git).
//
// Trois écarts entre le site web et l'application, tous dus à Tauri :
//   1. Tauri sert `index.html` à la racine et en repli de toute route inconnue ; le site produit sa
//      page de repli sous le nom `200.html`. Elle est copiée sous le nom `index.html`.
//   2. La balise <meta> de CSP posée par SvelteKit pour le site (`connect-src 'self'`) interdirait
//      l'IPC de Tauri, et — sur les WebView Android qui reçoivent les scripts d'initialisation par
//      injection dans le HTML — ces scripts eux-mêmes. Elle est retirée : la CSP de l'application
//      est celle de `tauri.conf.json` (au moins aussi stricte), que Tauri pose en en-tête en y
//      ajoutant l'empreinte des scripts en ligne de la page.
//   3. Le service worker n'est pas enregistré dans Tauri (ARCHITECTURE §4.4) : il n'est pas embarqué.
//
// Ce script disparaît si la construction du frontend produit directement ces fichiers quand
// `TAURI_ENV_PLATFORM` est défini (voir README.md, « Demandes au coordinateur »).

import { cp, mkdir, readdir, readFile, rm, stat, writeFile } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
// Même variable que `vite.config.ts` : `make` construit dans un dossier par agent.
const source = resolve(root, '..', process.env.BUILD_DIR ?? 'build');
const target = join(root, 'dist');
const fallback = '200.html';
const skipped = new Set(['service-worker.js', fallback]);
const metaCsp = /[ \t]*<meta\s+http-equiv="content-security-policy"[^>]*>\s*\n?/i;

// L'application sert toutes les instances : les pages propres à l'une d'elles n'y entrent pas
// (FS MOB-01, PUB-10).
const custom = resolve(root, '../src/routes/[locale=locale]/(site)/(custom)');
const customPages = (await readdir(custom).catch(() => [])).filter((name) => !name.startsWith('.'));
if (customPages.length > 0) {
	console.error(
		`prepare-dist : pages propres à une instance dans (custom)/ : ${customPages.join(', ')}. ` +
			"L'application se construit depuis un dépôt sans ces pages."
	);
	process.exit(1);
}

try {
	await stat(join(source, fallback));
} catch {
	console.error(`prepare-dist : ${join(source, fallback)} est introuvable — lancer « pnpm build ».`);
	process.exit(1);
}

await rm(target, { recursive: true, force: true });
await mkdir(target, { recursive: true });
await cp(source, target, {
	recursive: true,
	filter: (path) => !(dirname(path) === source && skipped.has(path.slice(source.length + 1)))
});

const html = await readFile(join(source, fallback), 'utf8');
if (!metaCsp.test(html)) {
	console.warn('prepare-dist : aucune balise <meta> de CSP dans 200.html (rien à retirer).');
}
await writeFile(join(target, 'index.html'), html.replace(metaCsp, ''));
console.log(`prepare-dist : ${target} prêt (index.html = 200.html sans <meta> de CSP).`);
