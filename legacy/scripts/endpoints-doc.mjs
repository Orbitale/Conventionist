#!/usr/bin/env node
/**
 * Generates `docs/ENDPOINTS.md`: for every command, its Rust/Tauri endpoint, HTTP API endpoint and
 * local DB (demo) endpoint, side by side.
 *
 * It only reads three things:
 * - the TS registries (`name: { access: 'user', handler: fn, targets? }`) of
 *   `src/lib/backend/commands/*.ts` (HTTP API + local DB) and `src/lib/server/commands/*.ts`
 *   (web only);
 * - the `#[tauri::command]` of each `src-tauri/src/commands/<command>.rs` (one per file): its
 *   parameters, its result and its access check (`ctx.user()?` / `ctx.admin()?`);
 * - `docs/COMMANDS.md` (section of each command).
 *
 * `--check`: exit 1 if the file is stale or if TS and Rust disagree (missing command, access).
 */
import { readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const ROOT = fileURLToPath(new URL('..', import.meta.url));
const read = (path) => readFileSync(ROOT + path, 'utf8');
const lineOf = (source, index) => source.slice(0, index).split('\n').length;
const camel = (name) => name.replace(/_([a-z])/g, (_, c) => c.toUpperCase());
const OUTPUT = 'docs/ENDPOINTS.md';
const LOCAL_TARGETS = ['tauri', 'demo'];

// TS registries ------------------------------------------------------------------------------

const ts = {};
for (const [dir, webOnly] of [
	['src/lib/backend/commands', false],
	['src/lib/server/commands', true]
]) {
	for (const file of readdirSync(ROOT + dir)) {
		if (!file.endsWith('.ts') || file.includes('.test.') || file === 'index.ts') continue;
		const path = `${dir}/${file}`;
		const source = read(path);
		const entry =
			/^\s*([a-z_]+):\s*\{\s*access:\s*'([a-z]+)',\s*handler:\s*(\w+)(?:,\s*targets:\s*(\w+|\[[^\]]*\]))?\s*\}/gm;
		for (const match of source.matchAll(entry)) {
			const [, name, access, handler, targets] = match;
			const definition = new RegExp(`(?:function|const)\\s+${handler}\\b`).exec(source);
			ts[name] = {
				access,
				targets: targets
					? targets === 'LOCAL_TARGETS'
						? LOCAL_TARGETS
						: [...targets.matchAll(/'([a-z]+)'/g)].map((m) => m[1])
					: webOnly
						? ['web']
						: ['tauri', 'demo', 'web'],
				file: path,
				line: lineOf(source, definition?.index ?? match.index)
			};
		}
	}
}

// Rust: one #[tauri::command] per file of src-tauri/src/commands/ ----------------------------

const COMMANDS_DIR = 'src-tauri/src/commands';
const rust = {};
for (const file of readdirSync(ROOT + COMMANDS_DIR)) {
	if (!file.endsWith('.rs') || file === 'mod.rs') continue;
	const path = `${COMMANDS_DIR}/${file}`;
	const source = read(path);
	const match =
		/^pub fn (\w+)\(\s*db: Db<'_>,?([^)]*)\)\s*->\s*AppResult<([\s\S]+?)>\s*\{([^}]*)/m.exec(
			source
		);
	if (!match) continue;
	const [, name, params, result, body] = match;
	rust[name] = {
		params: [...params.matchAll(/(\w+):/g)].map((m) => camel(m[1])),
		result: result.replace(/\s+/g, ' ').trim(),
		access: body.includes('ctx.admin()?')
			? 'admin'
			: body.includes('ctx.user()?')
				? 'user'
				: 'public',
		file: path,
		line: lineOf(source, match.index)
	};
}

// Contract -----------------------------------------------------------------------------------

const contract = {};
let section = '';
for (const line of read('docs/COMMANDS.md').split('\n')) {
	const heading = /^#{2,3}\s+(.*)$/.exec(line);
	if (heading)
		section = heading[1]
			.replace(/\s*[(—].*$/, '')
			.replace(/^\d+(\.\d+)*\.?\s+/, '')
			.trim();
	const row = /^\|\s*`([a-z_]+)`\s*\|/.exec(line);
	if (row && !contract[row[1]]) contract[row[1]] = { section };
}

// Checks -------------------------------------------------------------------------------------

const order = Object.keys(contract);
const rank = (name) => (order.includes(name) ? order.indexOf(name) : order.length);
const names = [...new Set([...Object.keys(ts), ...Object.keys(rust)])].sort(
	(a, b) => rank(a) - rank(b) || a.localeCompare(b)
);

const issues = [];
for (const name of names) {
	const t = ts[name];
	const r = rust[name];
	const problems = [];
	if (!contract[name]) problems.push('absente de COMMANDS.md');
	if (t?.targets.includes('tauri') && !r) problems.push('absente de src-tauri/src/commands/');
	if (r && !t) problems.push('absente du registre TS');
	if (r && t && !t.targets.includes('tauri'))
		problems.push('réservée au web côté TS mais exposée par Tauri');
	if (t && r?.access && t.access !== r.access)
		problems.push(`accès différent (TS \`${t.access}\`, Rust \`${r.access}\`)`);
	if (problems.length) issues.push(`\`${name}\` : ${problems.join(' ; ')}`);
}

// Markdown -----------------------------------------------------------------------------------

const link = (file, line) => `[\`${file.split('/').pop()}:${line}\`](../${file}#L${line})`;

let md = `# Points d'accès : Rust (Tauri) · API HTTP · base locale

> Généré par \`node scripts/endpoints-doc.mjs\` : ne pas éditer à la main. Avec \`--check\`, le
> script échoue si ce fichier n'est plus à jour ou si TS et Rust divergent (commande absente,
> accès différent).

Chaque commande de \`docs/COMMANDS.md\` existe sous trois formes, toutes appelées par
\`api_call(commande, params)\` (\`src/lib/api.ts\`) :

- **Rust / Tauri** : la \`#[tauri::command]\` du fichier \`src-tauri/src/commands/<commande>.rs\`,
  qui appelle les fonctions SQL de \`src-tauri/src/entities/\` (SQLite natif).
- **API HTTP** : \`POST /api/commands/<commande>\`, qui exécute la fonction du registre TS
  (\`node:sqlite\`).
- **Base locale** : la démo exécute **la même** fonction TS dans le navigateur (sql.js + IndexedDB).

L'API HTTP et la base locale partagent donc le même code ; Rust le réimplémente, et les scénarios
\`tests/contract/scenarios/*.json\` vérifient que les deux se comportent de la même façon.

Un « — » est volontaire : l'authentification et les comptes n'existent que sur le web
(\`src/lib/server/commands/\`), et \`reset_demo_data\` que sur les cibles locales.

| Commande | Accès | Paramètres | Résultat | Rust / Tauri | API HTTP | Base locale |
|---|---|---|---|---|---|---|
`;
let current = '';
for (const name of names) {
	const t = ts[name];
	const r = rust[name];
	const sectionName = contract[name]?.section ?? 'Non documentée';
	if (sectionName !== current) {
		current = sectionName;
		md += `| **${sectionName}** | | | | | | |\n`;
	}
	const tsLink = t ? link(t.file, t.line) : '—';
	const params = r ? r.params.map((p) => `\`${p}\``).join(', ') || '—' : 'voir COMMANDS.md';
	const result = r ? `\`${r.result}\`` : 'voir COMMANDS.md';
	md += `| \`${name}\` | ${t?.access ?? r?.access} | ${params} | ${result} | ${
		r ? link(r.file, r.line) : '—'
	} | ${t?.targets.includes('web') ? tsLink : '—'} | ${
		t?.targets.includes('demo') ? tsLink : '—'
	} |\n`;
}
md += `
## Incohérences

${issues.length ? issues.map((i) => `- ${i}`).join('\n') : 'Aucune.'}
`;

if (process.argv.includes('--check')) {
	issues.forEach((issue) => console.error(issue));
	const stale = read(OUTPUT) !== md;
	if (stale) console.error(`${OUTPUT} n'est plus à jour : lancer node scripts/endpoints-doc.mjs`);
	process.exit(issues.length || stale ? 1 : 0);
}
writeFileSync(ROOT + OUTPUT, md);
console.log(`${OUTPUT}: ${names.length} commands, ${issues.length} issue(s)`);
