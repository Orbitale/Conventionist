import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { http, setApiBaseUrl } from '#lib/api/http.ts';
import { mswTransport, simulationHandlers, type MswTransport } from '#lib/api/msw.ts';
import { createApiSimulation, type ApiSimulation } from '#lib/api/simulation.ts';
import { setTransport } from '#lib/api/transport.ts';
import { ANONYMOUS, clearCache, listEntries } from '#lib/offline/cache.ts';
import {
	network,
	reportNetworkFailure,
	reportNetworkSuccess,
	resetNetworkForTests
} from '#lib/offline/network.svelte.ts';
import { MOCK_ACCOUNTS, MOCK_PASSWORD, MOCK_TOTP } from './mock-accounts.ts';
import {
	login,
	loadSession,
	logout,
	onSessionChange,
	resetSessionForTests,
	session,
	startSession
} from './session.svelte.ts';

let simulation: ApiSimulation;
let transport: MswTransport;

const credentials = (role: keyof typeof MOCK_ACCOUNTS, personalDevice: boolean) => ({
	email: MOCK_ACCOUNTS[role].email,
	password: MOCK_PASSWORD,
	personalDevice
});
const accountEntries = async () => (await listEntries()).filter((e) => e.account !== ANONYMOUS);
const logoutRequests = () =>
	simulation.requests.filter((request) => request.path === '/api/auth/logout');

/** Simule un rechargement de page : l'état en mémoire disparaît, le stockage local reste. */
function reloadPage(): void {
	resetSessionForTests();
}

beforeEach(async () => {
	localStorage.clear();
	await clearCache();
	resetNetworkForTests();
	resetSessionForTests();
	setApiBaseUrl('');
	simulation = createApiSimulation();
	transport = mswTransport(simulationHandlers(simulation));
	setTransport(transport);
});

afterEach(() => {
	resetSessionForTests();
	setTransport(undefined);
	setApiBaseUrl(undefined);
	resetNetworkForTests();
	localStorage.clear();
});

describe('session', () => {
	it('sans session, le visiteur est anonyme', async () => {
		await startSession();

		expect(session.status).toBe('anonymous');
		expect(session.can('account')).toBe(false);
	});

	it('connexion : compte courant et droits effectifs', async () => {
		await startSession();
		const outcome = await login(credentials('eventManager', false));

		expect(outcome.status).toBe('authenticated');
		expect(session.account?.displayName).toBe(MOCK_ACCOUNTS.eventManager.displayName);
		expect(session.can('manage')).toBe(true);
		expect(session.can('instance')).toBe(false);
	});

	it('un seul résultat d’échec, que le compte existe ou non (SEC-09)', async () => {
		await startSession();

		const wrongPassword = await login({ ...credentials('admin', false), password: 'faux' });
		const unknown = await login({ email: 'x@y.invalid', password: 'faux', personalDevice: false });

		expect(wrongPassword).toEqual({ status: 'failed' });
		expect(unknown).toEqual({ status: 'failed' });
		expect(session.status).toBe('anonymous');
	});

	it('second facteur demandé dans un second temps', async () => {
		await startSession();

		expect(await login(credentials('superAdmin', false))).toEqual({ status: 'totp_required' });
		const outcome = await login({ ...credentials('superAdmin', false), totp: MOCK_TOTP });

		expect(outcome.status).toBe('authenticated');
		expect(session.can('instance')).toBe(true);
	});
});

describe('cache des espaces connectés (FS HL-07, HL-08)', () => {
	it('inactif par défaut : ni cache, ni mémoire locale du compte', async () => {
		await startSession();
		await login(credentials('eventManager', false));
		await http('/api/_kit/items');

		expect(session.personalDevice).toBe(false);
		expect(await accountEntries()).toEqual([]);
		expect(localStorage.getItem('conventionist:last-account')).toBeNull();
	});

	it('actif après le choix « appareil personnel »', async () => {
		await startSession();
		await login(credentials('eventManager', true));
		await http('/api/_kit/items');

		expect(session.personalDevice).toBe(true);
		expect((await accountEntries()).map((entry) => entry.account)).toEqual([
			MOCK_ACCOUNTS.eventManager.id
		]);
	});

	it('le choix survit à un rechargement de la page', async () => {
		await startSession();
		await login(credentials('eventManager', true));

		reloadPage();
		await startSession();

		expect(session.authenticated).toBe(true);
		expect(session.personalDevice).toBe(true);
		expect(session.restoredOffline).toBe(false);
	});

	it('la mémoire locale ne contient aucun jeton ni mot de passe (SEC-11)', async () => {
		await startSession();
		await login(credentials('eventManager', true));

		const stored = JSON.stringify({ ...localStorage });
		expect(stored).not.toContain(MOCK_PASSWORD);
		expect(stored.toLowerCase()).not.toContain('token');
		expect(stored.toLowerCase()).not.toContain('bearer');
	});

	it('après déconnexion, la partition du compte est vide ; la partition anonyme reste', async () => {
		await startSession();
		await login(credentials('eventManager', true));
		await http('/api/_kit/items');
		await http('/api/_kit/image');
		// Lecture publique (404 ici, donc non mise en cache) puis entrée anonyme posée à la main.
		const { writeEntry } = await import('#lib/offline/cache.ts');
		await writeEntry({ instance: location.origin, account: ANONYMOUS }, '/api/instance', {
			contentType: 'application/ld+json',
			body: '{}'
		});
		expect(await accountEntries()).toHaveLength(2);

		await logout();

		expect(session.status).toBe('anonymous');
		expect(await accountEntries()).toEqual([]);
		expect((await listEntries()).map((entry) => entry.account)).toEqual([ANONYMOUS]);
		expect(localStorage.getItem('conventionist:last-account')).toBeNull();
		expect(logoutRequests()).toHaveLength(1);
	});

	it('changement de compte : la partition du compte précédent disparaît', async () => {
		await startSession();
		await login(credentials('eventManager', true));
		await http('/api/_kit/items');

		await login(credentials('admin', true));
		await http('/api/_kit/items?page=2');

		const accounts = new Set((await accountEntries()).map((entry) => entry.account));
		expect([...accounts]).toEqual([MOCK_ACCOUNTS.admin.id]);
	});

	it('révocation (401) : purge et retour à l’état anonyme', async () => {
		const events: string[] = [];
		await startSession();
		onSessionChange((event) => events.push(event));
		await login(credentials('eventManager', true));
		await http('/api/_kit/items');

		simulation.revokeSession();
		await http('/api/_kit/items');
		await expect.poll(() => session.status).toBe('anonymous');

		expect(await accountEntries()).toEqual([]);
		expect(events).toEqual(['login', 'expired']);
	});
});

describe('hors ligne (FS HL-04, ARCHITECTURE §4.4)', () => {
	it('démarrage hors ligne : le dernier compte est repris de la mémoire locale', async () => {
		await startSession();
		await login(credentials('eventManager', true));
		const online = await http<{ data: unknown }>('/api/_kit/items');

		reloadPage();
		transport.offline = true;
		await startSession();

		expect(network.online).toBe(false);
		expect(session.authenticated).toBe(true);
		expect(session.restoredOffline).toBe(true);
		expect(session.account?.id).toBe(MOCK_ACCOUNTS.eventManager.id);
		// La partition de cache du compte est de nouveau lisible.
		expect((await http<{ data: unknown }>('/api/_kit/items')).data).toEqual(online.data);
	});

	it('démarrage hors ligne sans appareil personnel : anonyme', async () => {
		await startSession();
		await login(credentials('eventManager', false));

		reloadPage();
		transport.offline = true;
		await startSession();

		expect(session.status).toBe('anonymous');
	});

	it('une session dont l’expiration connue est passée n’est pas reprise', async () => {
		await startSession();
		await login(credentials('eventManager', true));
		const memo = JSON.parse(localStorage.getItem('conventionist:last-account') ?? '{}');
		memo.account.sessionExpiresAt = new Date(Date.now() - 1000).toISOString();
		localStorage.setItem('conventionist:last-account', JSON.stringify(memo));
		await http('/api/_kit/items');

		reloadPage();
		transport.offline = true;
		await startSession();

		expect(session.status).toBe('anonymous');
		expect(await accountEntries()).toEqual([]);
	});

	it('déconnexion hors ligne : purge immédiate, aucune requête, révocation au retour du réseau', async () => {
		await startSession();
		await login(credentials('eventManager', true));
		await http('/api/_kit/items');
		transport.offline = true;
		reportNetworkFailure();
		const callsBefore = transport.calls.length;

		await logout();

		// Rien n'a quitté l'appareil, et pourtant plus rien du compte ne reste localement.
		expect(transport.calls).toHaveLength(callsBefore);
		expect(session.status).toBe('anonymous');
		expect(await accountEntries()).toEqual([]);
		expect(localStorage.getItem('conventionist:last-account')).toBeNull();
		expect(simulation.account).not.toBeNull();

		// Retour du réseau : la révocation part, la session du serveur est fermée.
		transport.offline = false;
		reportNetworkSuccess();
		await expect.poll(() => logoutRequests().length).toBe(1);
		await expect.poll(() => simulation.account).toBeNull();
		expect(session.status).toBe('anonymous');
	});

	it('déconnexion hors ligne puis rechargement en ligne : la session n’est pas rouverte', async () => {
		await startSession();
		await login(credentials('eventManager', true));
		transport.offline = true;
		reportNetworkFailure();
		await logout();

		reloadPage();
		resetNetworkForTests();
		transport.offline = false;
		await startSession();

		expect(logoutRequests()).toHaveLength(1);
		expect(session.status).toBe('anonymous');
		await loadSession(true);
		expect(session.status).toBe('anonymous');
	});
});
