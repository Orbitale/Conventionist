import { clearMocks, mockIPC } from '@tauri-apps/api/mocks';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { dictionaries, setupI18n } from '#lib/i18n/index.ts';
import { ANONYMOUS, clearCache, listEntries, writeEntry } from '#lib/offline/cache.ts';
import { readAccountMemo, setMemoScope, writeAccountMemo } from '#lib/session/local-memo.ts';
import { MOCK_ACCOUNTS } from '#lib/session/mock-accounts.ts';
import { closeOverlay } from './back-button.ts';
import { instances, loadInstances, removeInstance } from './instances.svelte.ts';
import type { InstancesState, InstanceView } from './native.ts';

const view = (id: string, active: boolean): InstanceView => ({
	id,
	name: `Asso ${id}`,
	instanceName: `Asso ${id}`,
	label: null,
	baseUrl: `https://${id}.example`,
	origin: `https://${id}.example:443`,
	host: `${id}.example`,
	logoPath: null,
	apiVersion: '1.0.0',
	minClientVersion: '0.1.0',
	compatibility: 'compatible',
	demo: false,
	active,
	loggedIn: true
});

let registry: InstancesState;

beforeEach(async () => {
	setupI18n('fr');
	localStorage.clear();
	await clearCache();
	registry = {
		activeId: 'a',
		instances: [view('a', true), view('b', false)],
		clientVersion: '0.1.0'
	};
	mockIPC((command, args) => {
		if (command === 'list_instances') return registry;
		if (command === 'session_state') return { loggedIn: true, persistent: true };
		if (command === 'remove_instance') {
			const { instanceId } = args as { instanceId: string };
			registry = {
				...registry,
				instances: registry.instances.filter((instance) => instance.id !== instanceId)
			};
			return registry;
		}
		throw { code: 'internal', message: command };
	});
});

afterEach(() => {
	clearMocks();
	setMemoScope(null);
	localStorage.clear();
});

describe('instances de l’application', () => {
	it('le retrait efface le cache et le compte de cette instance, et d’elle seule (SEC-20 e)', async () => {
		const account = MOCK_ACCOUNTS.participant;
		for (const id of ['a', 'b']) {
			const origin = `https://${id}.example:443`;
			setMemoScope(origin);
			writeAccountMemo({ instance: origin, account, personalDevice: true });
			for (const owner of [ANONYMOUS, account.id]) {
				await writeEntry({ instance: origin, account: owner }, '/api/x', {
					contentType: 'application/json',
					body: '{}'
				});
			}
		}
		await loadInstances();
		await removeInstance(view('b', false));

		expect(instances.all.map((instance) => instance.id)).toEqual(['a']);
		const left = await listEntries();
		expect(left).toHaveLength(2);
		expect(left.every((entry) => entry.instance === 'https://a.example:443')).toBe(true);
		setMemoScope('https://b.example:443');
		expect(readAccountMemo('https://b.example:443')).toBeNull();
		setMemoScope('https://a.example:443');
		expect(readAccountMemo('https://a.example:443')?.account.id).toBe(account.id);
	});

	it('au démarrage, rien ne reste d’une instance absente du registre', async () => {
		await writeEntry({ instance: 'https://gone.example:443', account: ANONYMOUS }, '/api/x', {
			contentType: 'application/json',
			body: '{}'
		});
		await loadInstances();

		expect(await listEntries()).toEqual([]);
	});

	it('chaque code d’erreur de la coquille a un message', async () => {
		const source = await import('../../../src-tauri/src/error.rs?raw');
		const body = /pub enum ErrorCode \{([\s\S]*?)\n\}/.exec(source.default)?.[1] ?? '';
		const codes = [...body.matchAll(/^\s{4}([A-Z]\w+),/gm)].map(([, name = '']) =>
			name.replace(/(?<!^)([A-Z])/g, '_$1').toLowerCase()
		);
		const messages = dictionaries().fr.mobile?.errors;

		expect(codes.length).toBeGreaterThan(10);
		expect(Object.keys(messages as object)).toEqual(expect.arrayContaining(codes));
	});
});

describe('bouton Retour', () => {
	it('ferme la fenêtre modale ouverte avant de quitter la page', () => {
		// eslint-disable-next-line no-restricted-syntax -- balisage constant du test
		document.body.innerHTML = '<div class="bx--modal is-visible"><button>ok</button></div>';
		let keys: string[] = [];
		document.querySelector('.bx--modal')?.addEventListener('keydown', (event) => {
			keys.push((event as KeyboardEvent).key);
		});
		document.querySelector('button')?.focus();

		expect(closeOverlay()).toBe(true);
		expect(keys).toEqual(['Escape']);

		keys = [];
		document.body.replaceChildren();
		expect(closeOverlay()).toBe(false);
	});
});
