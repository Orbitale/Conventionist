/**
 * Page propre à une instance (FS PUB-10, docs/CUSTOMIZING.md) : la page d'exemple, copiée dans
 * `(custom)/` et ajoutée au menu, se construit et répond à `/fr/a-propos`.
 *
 * Tout se passe dans une COPIE du frontend : l'arbre de travail partagé n'est jamais modifié.
 */
import { execFile, spawn, type ChildProcess } from 'node:child_process';
import { cp, mkdtemp, readFile, rm, symlink, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { expect, test } from './fixtures/index.ts';

const run = promisify(execFile);
const FRONTEND = fileURLToPath(new URL('..', import.meta.url));

async function freePort(): Promise<number> {
	return new Promise((resolve, reject) => {
		const server = createServer();
		server.on('error', reject);
		server.listen(0, '127.0.0.1', () => {
			const address = server.address();
			server.close(() => resolve(typeof address === 'object' && address ? address.port : 0));
		});
	});
}

test('la page d’exemple copiée répond à /fr/a-propos et figure au menu', async ({
	page
}, testInfo) => {
	test.skip(testInfo.project.name !== 'chromium-desktop', 'Une construction suffit.');
	test.setTimeout(300_000);
	const copy = await mkdtemp(join(tmpdir(), 'conventionist-custom-'));
	let server: ChildProcess | undefined;
	try {
		for (const entry of [
			'src',
			'static',
			'scripts',
			'package.json',
			'tsconfig.json',
			'vite.config.ts'
		]) {
			await cp(join(FRONTEND, entry), join(copy, entry), { recursive: true });
		}
		await symlink(join(FRONTEND, 'node_modules'), join(copy, 'node_modules'));

		// Les deux gestes décrits par le guide.
		await cp(
			join(copy, 'src/lib/site/example/a-propos'),
			join(copy, 'src/routes/[locale=locale]/(site)/(custom)/a-propos'),
			{ recursive: true }
		);
		const config = join(copy, 'src/site.config.ts');
		const before = await readFile(config, 'utf8');
		const after = before.replace(
			"{ label: 'public.recover.title', to: '/registrations' }\n\t\t// {",
			"{ label: 'public.recover.title', to: '/registrations' },\n\t\t{"
		);
		expect(after).not.toBe(before);
		await writeFile(config, after);

		const env = { ...process.env, BUILD_DIR: 'build', SVELTE_KIT_DIR: '.svelte-kit' };
		await run('node_modules/.bin/vite', ['build'], { cwd: copy, env, maxBuffer: 64 * 1024 * 1024 });

		const port = await freePort();
		server = spawn('node', ['scripts/serve-static.mjs'], {
			cwd: copy,
			env: { ...env, PREVIEW_PORT: String(port) },
			stdio: 'ignore'
		});
		const origin = `http://127.0.0.1:${port}`;
		await expect
			.poll(async () => (await fetch(`${origin}/200.html`).catch(() => undefined))?.status)
			.toBe(200);

		await page.goto(`${origin}/fr/a-propos`);
		await expect(page.getByTestId('page-title')).toHaveText('À propos de notre association');
		await expect(page.getByRole('menuitem', { name: 'À propos', exact: true })).toHaveAttribute(
			'aria-current',
			'page'
		);
		await page.goto(`${origin}/en/a-propos`);
		await expect(page.getByTestId('page-title')).toHaveText('About our association');
	} finally {
		server?.kill();
		await rm(copy, { recursive: true, force: true });
	}
});
