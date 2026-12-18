/**
 * Non-régression de la revue de sécurité du client (docs/reviews/security-client.md) : liens,
 * retours, jetons, chemins d'API, en-têtes et règles de lint.
 */
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { ESLint } from 'eslint';
import { afterEach, describe, expect, it } from 'vitest';
import { deleteActivity } from '#lib/api/generated/endpoints/activity/activity.ts';
import { safeFilename } from '#lib/api/files.ts';
import { http, setApiBaseUrl } from '#lib/api/http.ts';
import { setTransport } from '#lib/api/transport.ts';
import { switchLocalePath } from '#lib/i18n/index.ts';
import { resetNetworkForTests } from '#lib/offline/network.svelte.ts';
import { loginPath, safeReturnPath } from '#lib/session/return-path.ts';
import { misleadingTarget, safeHref } from '#lib/session/sanitize.ts';
import { load } from '../../routes/[locale=locale]/+layout.ts';

const source = (path: string) => readFileSync(new URL(path, import.meta.url), 'utf8');
const BASE = 'https://asso.example';
const TOKEN = 'jeton-secret';
const ID = '0195c3a0-0000-7000-8000-00000000e001';

function recordRequests(): string[] {
	const urls: string[] = [];
	setApiBaseUrl('');
	setTransport({
		client: 'web',
		async request(url) {
			urls.push(new URL(url, BASE).pathname);
			return new Response(null, { status: 204 });
		}
	});
	return urls;
}

afterEach(() => {
	setTransport(undefined);
	setApiBaseUrl(undefined);
	resetNetworkForTests();
});

describe('CLI-01, CLI-07 : un jeton de lien signé ne passe ni dans une requête ni dans un lien (SEC-13, SEC-17)', () => {
	it('le retour après connexion ne porte pas le jeton', () => {
		const path = loginPath('fr', `/fr/account/volunteering?a=1#token=${TOKEN}`);
		expect(path).toBe('/fr/account/login?returnTo=%2Ffr%2Faccount%2Fvolunteering%3Fa%3D1');
	});

	it('le lien de changement de langue ne porte pas le jeton', () => {
		const url = { pathname: '/fr/link/registration', search: '', hash: `#token=${TOKEN}` };
		expect(switchLocalePath(url, 'en')).toBe('/en/link/registration');
	});

	it('une ancre ordinaire est conservée', () => {
		expect(loginPath('fr', '/fr/manage#liste')).toContain('%23liste');
		expect(switchLocalePath({ pathname: '/fr/a', search: '', hash: '#liste' }, 'en')).toBe(
			'/en/a#liste'
		);
	});
});

describe('CLI-08 : le retour après connexion ne rend jamais une adresse externe (SEC-13)', () => {
	it.each(['/a/..//evil.example', '/.//evil.example', '/fr/%2e%2e//evil.example/x'])(
		'%s',
		(raw) => {
			expect(safeReturnPath(raw, '/fr/account')).toBe('/fr/account');
		}
	);
});

describe('CLI-02 : un lien mal encodé perd son lien, la page s’affiche (SEC-08)', () => {
	it.each(['mailto:%ZZ', 'mailto:a%E9@x.example'])('%s', (href) => {
		expect(() => misleadingTarget('contact', href)).not.toThrow();
		expect(safeHref(href)).toBeUndefined();
	});

	it('un lien bien formé reste un lien', () => {
		expect(safeHref('mailto:a%20b@x.example')).toBe('mailto:a%20b@x.example');
	});
});

describe('CLI-10 : la vraie destination est montrée malgré un texte déguisé (SEC-08)', () => {
	it.each([
		'ma-banque.example\u200b',
		'ma-\u00adbanque.example',
		'ma-banque.example',
		'bücher.example',
		'Voir https://ma-banque.example',
		'Voir ma-banque.example, page 2',
		'(ma-banque.example)'
	])('%s', (text) => {
		expect(misleadingTarget(text, 'https://evil.example/')).toBe('evil.example');
	});

	it.each([
		['evil.example', 'https://evil.example/'],
		['Voir www.evil.example.', 'https://evil.example/'],
		['bücher.example', 'https://xn--bcher-kva.example/'],
		['Notre règlement', 'https://evil.example/']
	])('pas d’avertissement inutile : %s', (text, href) => {
		expect(misleadingTarget(text, href)).toBeUndefined();
	});
});

describe('CLI-03 : un paramètre ne change pas l’opération d’API appelée', () => {
	it('chaque paramètre de chemin est encodé par le client généré', async () => {
		const urls = recordRequests();
		await deleteActivity('../venues/42?x#y');
		expect(urls).toEqual(['/api/activities/..%2Fvenues%2F42%3Fx%23y']);
	});

	it.each(['..', '.'])('un segment « %s » n’est jamais envoyé', async (id) => {
		const urls = recordRequests();
		await expect(deleteActivity(id)).rejects.toThrow();
		expect(urls).toEqual([]);
	});

	it.each(['/api/activities/%2e%2e', '/api/activities/.%2E/venues/42', '/api/a\\..\\b'])(
		'un chemin écrit à la main ne remonte pas non plus : %s',
		async (path) => {
			const urls = recordRequests();
			await expect(http(path, { method: 'DELETE' })).rejects.toThrow();
			expect(urls).toEqual([]);
		}
	);

	const open = (params: Record<string, string>) =>
		load({
			params: { locale: 'fr', ...params },
			route: { id: '/[locale=locale]' }
		} as unknown as Parameters<typeof load>[0]);

	it.each([
		{ id: '../venues/42' },
		{ id: ID, mapId: '..' },
		{ id: `${ID}#` },
		{ parametreFutur: 'x' },
		{ slug: '../../me' }
	])('page introuvable pour %o', (params) => {
		expect(() => open(params as unknown as Record<string, string>)).toThrow(
			expect.objectContaining({ status: 404 })
		);
	});

	it('les identifiants valables ouvrent la page', () => {
		expect(open({ id: ID, slug: 'festival-2027' })).toEqual({ locale: 'fr' });
	});
});

describe('CLI-05 : la CSP des fichiers posée par l’API survit au serveur web (SEC-10)', () => {
	it('le Caddyfile ne pose la sienne que si la réponse n’en a pas', () => {
		const lines = source('../../../../docker/php/Caddyfile').match(
			/^\s*\S*Content-Security-Policy\s.*$/gm
		);
		expect(lines?.map((line) => line.trim())).toEqual([
			`?Content-Security-Policy "frame-ancestors 'none'"`
		]);
	});
});

describe('CLI-09 : un nom de fichier ne déguise pas son extension', () => {
	it.each(['\u202e', '\u2066', '\u200b', '\u200f', '\u061c', '\u00ad', '\u{e0041}'])(
		'caractère invisible %#',
		(invisible) => {
			expect(safeFilename(`rapport${invisible}fdp.exe`)).toBe('rapportfdp.exe');
		}
	);
});

describe('CLI-11 : la page ne s’affiche pas dans le cadre d’un autre site (SEC-27)', () => {
	function run(framed: boolean) {
		const style: Record<string, string> = {};
		let stopped = false;
		const self = {};
		const window = { self, top: framed ? {} : self, stop: () => (stopped = true) };
		runInNewContext(source('../../../static/anti-frame.js'), {
			window,
			document: {
				documentElement: {
					style: { setProperty: (name: string, value: string) => (style[name] = value) }
				}
			}
		});
		return { style, stopped };
	}

	it('le script est chargé avant tout le reste, sans `defer`', () => {
		const html = source('../../app.html');
		expect(html).toMatch(/<script src="%sveltekit\.assets%\/anti-frame\.js"><\/script>/);
		expect(html.indexOf('anti-frame.js')).toBeLessThan(html.indexOf('%sveltekit.head%'));
	});

	it('dans un cadre, rien n’est affiché ni chargé', () => {
		expect(run(true)).toEqual({ style: { display: 'none' }, stopped: true });
	});

	it('hors d’un cadre, il ne fait rien', () => {
		expect(run(false)).toEqual({ style: {}, stopped: false });
	});
});

describe('HTML injecté refusé à la relecture automatique (SEC-08)', () => {
	it.each([
		'node.innerHTML = value;',
		'node.outerHTML = value;',
		'frame.srcdoc = value;',
		"node.insertAdjacentHTML('beforeend', value);",
		'node.setHTMLUnsafe(value);',
		'document.write(value);',
		"document.execCommand('insertHTML', false, value);"
	])(
		'%s',
		async (statement) => {
			const code = `export function f(node: any, frame: any, value: string) {\n\t${statement}\n\treturn [node, frame];\n}\n`;
			for (const filePath of ['src/lib/exemple.ts', 'src/lib/api/exemple.ts']) {
				const [result] = await new ESLint().lintText(code, { filePath });
				expect(result?.messages.map(({ ruleId }) => ruleId)).toContain('no-restricted-syntax');
			}
		},
		30_000
	);
});
