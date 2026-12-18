/**
 * Non-régression de la revue de sécurité du client (docs/reviews/security-client.md) : session,
 * cache hors ligne, onglets et données laissées à la personne suivante.
 */
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import type { CachePartition } from '#lib/offline/cache.ts';

const written: { account: string; url: string }[] = [];

// Node n'a pas IndexedDB : on observe ce que la couche réseau demande d'écrire.
vi.mock('#lib/offline/cache.ts', async (original) => ({
	...(await original<typeof import('#lib/offline/cache.ts')>()),
	writeEntry: async (partition: CachePartition, url: string) => {
		written.push({ account: partition.account, url });
		return true;
	}
}));

const SECOND = 1000;
const MINUTE = 60 * SECOND;
const READ = '/api/me/registrations';

/** Le serveur, vu par tous les onglets du navigateur : un seul cookie, donc un seul compte. */
let cookie: string | null;
let logoutStatus: number;
let expiresAt: string | null;
let requests: string[];
let storage: Map<string, string>;

const json = (body: unknown, status = 200) =>
	new Response(JSON.stringify(body), {
		status,
		headers: { 'content-type': 'application/ld+json' }
	});

async function server(url: string, init: RequestInit): Promise<Response> {
	const method = init.method ?? 'GET';
	requests.push(`${method} ${url} (${cookie})`);
	if (url === '/api/auth/login') {
		cookie = (JSON.parse(init.body as string) as { email: string }).email;
		return json({ expiresAt });
	}
	if (url === '/api/auth/logout') {
		if (logoutStatus === 204) cookie = null;
		return logoutStatus === 204
			? new Response(null, { status: 204 })
			: json({ status: logoutStatus }, logoutStatus);
	}
	if (cookie === null) return json({ code: 'authentication_required' }, 401);
	return url === '/api/me' ? json({ id: cookie }) : json({ secret: cookie });
}

function memoryStorage(values: Map<string, string>) {
	return {
		getItem: (key: string) => values.get(key) ?? null,
		setItem: (key: string, value: string) => void values.set(key, value),
		removeItem: (key: string) => void values.delete(key)
	};
}

/** Un onglet : ses propres modules, donc son propre état, mais le stockage et le cookie partagés. */
async function openTab() {
	vi.resetModules();
	const { setTransport } = await import('#lib/api/transport.ts');
	const { http, setApiBaseUrl } = await import('#lib/api/http.ts');
	const session = await import('#lib/session/session.svelte.ts');
	const network = await import('#lib/offline/network.svelte.ts');
	const draft = await import('#lib/activities/draft.ts');
	const invitation = await import('#lib/account/invitation-memo.ts');
	const manage = await import('#lib/manage/layout/manage-context.svelte.ts');
	setApiBaseUrl('');
	setTransport({ client: 'web', request: server });
	const login = (email: string, personalDevice = true) =>
		session.login({ email, password: 'x', personalDevice });
	const tab = { ...session, ...network, ...draft, ...invitation, ...manage };
	tabs.push(tab);
	return { ...tab, http, setTransport, login };
}
const tabs: { resetSessionForTests(): void }[] = [];

// Premier chargement des modules : long sur une machine occupée, il ne compte dans aucun test.
beforeAll(async () => {
	(await openTab()).resetSessionForTests();
	tabs.length = 0;
}, 60_000);

beforeEach(() => {
	cookie = null;
	logoutStatus = 204;
	expiresAt = null;
	requests = [];
	written.length = 0;
	storage = new Map();
	vi.stubGlobal('localStorage', memoryStorage(storage));
	vi.stubGlobal('sessionStorage', memoryStorage(new Map()));
});

afterEach(() => {
	for (const tab of tabs.splice(0)) tab.resetSessionForTests();
	vi.useRealTimers();
	vi.unstubAllGlobals();
});

describe('CLI-04 : une déconnexion refusée par le serveur est dite et réessayée', () => {
	it.each([503, 429, 403])('statut %i : la révocation reste à faire', async (status) => {
		const tab = await openTab();
		await tab.login('A');
		logoutStatus = status;

		await tab.logout();

		expect(tab.session.status).toBe('anonymous');
		expect(tab.session.logoutPending).toBe(true);
		// Recharger la page ne rouvre pas la session, et l'avertissement y est encore.
		const reloaded = await openTab();
		await reloaded.loadSession();
		expect(reloaded.session.status).toBe('anonymous');
		expect(reloaded.session.logoutPending).toBe(true);
	});

	it('la révocation est réessayée sans action de la personne', async () => {
		const tab = await openTab();
		await tab.login('A');
		vi.useFakeTimers();
		logoutStatus = 503;
		await tab.logout();

		logoutStatus = 204;
		await vi.advanceTimersByTimeAsync(5 * MINUTE);

		expect(cookie).toBeNull();
		expect(tab.session.logoutPending).toBe(false);
	});

	it('une déconnexion déjà faite côté serveur (401) est réussie', async () => {
		const tab = await openTab();
		await tab.login('A');
		logoutStatus = 401;
		await tab.logout();
		expect(tab.session.logoutPending).toBe(false);
	});

	it('une révocation en attente ne ferme pas la session ouverte ensuite', async () => {
		const tab = await openTab();
		await tab.login('A');
		vi.useFakeTimers();
		logoutStatus = 503;
		await tab.logout();
		await tab.login('B');
		logoutStatus = 204;

		await vi.advanceTimersByTimeAsync(10 * MINUTE);

		expect(cookie).toBe('B');
		expect(tab.session.account?.id).toBe('B');
	});
});

describe('CLI-06 : une lecture en cours reste au compte qui l’a demandée (SEC-15)', () => {
	async function readAcross(
		change: (tab: Awaited<ReturnType<typeof openTab>>) => Promise<unknown>,
		answer: Response
	) {
		const tab = await openTab();
		await tab.startSession();
		await tab.login('A');
		let release: () => void = () => {};
		let sent: () => void = () => {};
		const started = new Promise<void>((resolve) => (sent = resolve));
		tab.setTransport({
			client: 'web',
			request: (url, init) => {
				if (url !== READ) return server(url, init);
				sent();
				return new Promise<Response>((resolve) => (release = () => resolve(answer)));
			}
		});
		const reading = tab.http(READ);
		await started;
		await change(tab);
		release();
		await reading;
		return tab;
	}

	it('témoin : sans changement de compte, la lecture va dans la partition de A', async () => {
		await readAcross(async () => {}, json({ secret: 'A' }));
		expect(written).toEqual([{ account: 'A', url: READ }]);
	});

	it('après un changement de compte, elle n’est rangée nulle part', async () => {
		await readAcross((tab) => tab.login('B'), json({ secret: 'A' }));
		expect(written).toEqual([]);
	});

	it('même si le premier compte est revenu entre-temps', async () => {
		await readAcross(
			async (tab) => {
				await tab.login('B');
				await tab.login('A');
			},
			json({ secret: 'A' })
		);
		expect(written).toEqual([]);
	});

	it('un 401 tardif de A ne déconnecte pas B', async () => {
		const tab = await readAcross((tab) => tab.login('B'), json({}, 401));
		await Promise.resolve();
		expect(tab.session.account?.id).toBe('B');
	});
});

describe('CLI-12 : les autres onglets suivent un changement de compte', () => {
	const reload = vi.fn();
	beforeEach(() => {
		reload.mockClear();
		vi.stubGlobal('location', { origin: 'https://asso.example', reload });
	});

	async function twoTabs() {
		const first = await openTab();
		await first.login('A');
		const second = await openTab();
		await second.startSession();
		expect(second.session.account?.id).toBe('A');
		return { first, second };
	}

	it('les données du nouveau compte ne vont pas dans le cache de l’ancien', async () => {
		const { first, second } = await twoTabs();
		await first.logout();
		await first.login('B', false);
		written.length = 0;

		await second.http(READ).catch(() => undefined);

		expect(written).toEqual([]);
		expect(requests).not.toContain(`GET ${READ} (B)`);
		expect(reload).toHaveBeenCalledOnce();
	});

	it('une saisie en cours est gardée et signalée, jamais envoyée sous le nouveau compte', async () => {
		const { first, second } = await twoTabs();
		const { holdUnsaved } = await import('#lib/ui/form/unsaved.ts');
		const release = holdUnsaved();
		await first.login('B');

		await expect(
			second.http(READ, { method: 'POST', body: JSON.stringify({ name: 'saisie' }) })
		).rejects.toThrow();

		expect(requests.filter((request) => request.startsWith(`POST ${READ}`))).toEqual([]);
		expect(reload).not.toHaveBeenCalled();
		expect(second.session.changedElsewhere).toBe('other-account');
		release();
	});

	it('une déconnexion dans un onglet déconnecte l’autre', async () => {
		const { first, second } = await twoTabs();
		await first.logout();
		await second.http(READ).catch(() => undefined);
		expect(second.session.status).toBe('anonymous');
	});

	it('se reconnecter avec le même compte ne dérange pas les autres onglets', async () => {
		const { first, second } = await twoTabs();
		await first.logout();
		await first.login('A');
		written.length = 0;

		await second.http(READ);

		expect(second.session.account?.id).toBe('A');
		expect(second.session.changedElsewhere).toBeNull();
		expect(reload).not.toHaveBeenCalled();
		expect(written).toEqual([{ account: 'A', url: READ }]);
	});
});

describe('CLI-13 : rien de personnel ne reste pour la personne suivante', () => {
	const leave = (tab: Awaited<ReturnType<typeof openTab>>) => {
		tab.saveProposalDraft('festival', {} as Parameters<typeof tab.saveProposalDraft>[1]);
		tab.rememberInvitation('jeton');
		tab.setManageEvents([{ id: '1', name: 'Évènement privé' }]);
	};
	const remains = (tab: Awaited<ReturnType<typeof openTab>>) => ({
		draft: tab.readProposalDraft('festival') !== undefined,
		invitation: tab.rememberedInvitation() !== undefined,
		events: tab.manageContext.events.length
	});
	const nothing = { draft: false, invitation: false, events: 0 };

	it('à la déconnexion', async () => {
		const tab = await openTab();
		await tab.login('A');
		leave(tab);
		await tab.logout();
		expect(remains(tab)).toEqual(nothing);
	});

	it('au changement de compte', async () => {
		const tab = await openTab();
		await tab.login('A');
		leave(tab);
		await tab.login('B');
		expect(remains(tab)).toEqual(nothing);
	});

	it('à la révocation de la session', async () => {
		const tab = await openTab();
		await tab.startSession();
		await tab.login('A');
		leave(tab);
		cookie = null;
		await tab.http(READ);
		await vi.waitFor(() => expect(tab.session.status).toBe('anonymous'));
		expect(remains(tab)).toEqual(nothing);
	});

	it('un visiteur qui se connecte garde sa proposition commencée et son invitation', async () => {
		const tab = await openTab();
		await tab.startSession();
		leave(tab);
		await tab.login('A');
		expect(remains(tab)).toMatchObject({ draft: true, invitation: true });
	});
});

describe('échéance de session atteinte pendant l’utilisation (SEC-15)', () => {
	async function expireAfter(prepare: (tab: Awaited<ReturnType<typeof openTab>>) => void) {
		vi.useFakeTimers();
		expiresAt = new Date(Date.now() + 40 * 24 * 60 * MINUTE).toISOString();
		const tab = await openTab();
		await tab.startSession();
		await tab.login('A');
		prepare(tab);
		await vi.advanceTimersByTimeAsync(40 * 24 * 60 * MINUTE + SECOND);
		return tab;
	}

	it('hors ligne, les données du compte ne sont plus affichées', async () => {
		const tab = await expireAfter((tab) => tab.reportNetworkFailure());
		expect(tab.session.status).toBe('anonymous');
	});

	it('en ligne, le serveur tranche : une horloge fausse ne déconnecte pas', async () => {
		const tab = await expireAfter(() => {});
		expect(tab.session.status).toBe('authenticated');
	});

	it('en ligne, la session réellement finie est fermée', async () => {
		const tab = await expireAfter(() => (cookie = null));
		expect(tab.session.status).toBe('anonymous');
	});
});
