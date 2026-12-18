/**
 * VRAIS comptes sur le backend de test (connexion réelle des tests de bout en bout).
 *
 * Tout passe par ce que le produit offre réellement, sans toucher aux entités ni à la base :
 * - `bin/console app:create-super-admin` (INST-01) crée un compte vérifié ;
 * - l'API active son second facteur (`/api/me/totp/setup` puis `/enable`) ;
 * - pour un compte ordinaire ou administrateur, un super-administrateur « semeur » (un par
 *   processus de test) retire le rôle de super-administrateur du compte créé, et donne au besoin
 *   `ROLE_ADMIN` (`/api/instance/users/{id}/revoke-role`, `/grant-role`).
 *
 * Chaque compte est NEUF (adresse aléatoire) : les tests restent indépendants et parallèles.
 *
 * Ce qui manque au serveur de bout en bout (voir le rapport du chantier F6) :
 * - aucun e-mail n'y part (transport Messenger en mémoire) : une invitation ne peut pas être
 *   acceptée, d'où le détour par la commande ;
 * - l'origine du site de test n'est pas dans les origines permises (`APP_PUBLIC_URL`) : les
 *   requêtes sont émises avec l'origine attendue par le backend (`allowedOrigin()`).
 */
import { execFile } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { nextTotpCode } from './totp.ts';

const run = promisify(execFile);
const BACKEND_DIR = fileURLToPath(new URL('../../../backend', import.meta.url));

/** Mot de passe commun des comptes de test réels (accepté par la politique SEC-04). */
export const REAL_PASSWORD = 'Epreuve-bout-en-bout-7412-conventionist';
/** Nom du cookie de session du site (SEC-11). */
export const SESSION_COOKIE = '__Host-conventionist';

export type RealRole = 'superAdmin' | 'admin' | 'participant' | 'englishSpeaker';

export type RealAccount = {
	id: string;
	email: string;
	displayName: string;
	password: string;
	locale: 'fr' | 'en';
	role: RealRole;
	/** Secret TOTP (base32) si le second facteur est actif. */
	totpSecret?: string;
	/** Prochain code TOTP acceptable (un code ne sert qu'une fois). */
	totp(): Promise<string>;
};

export function apiUrl(): string {
	return process.env.API_URL ?? `http://127.0.0.1:${process.env.API_PORT ?? 8100}`;
}

/** Origine que le backend de test accepte pour une écriture du site (SEC-13). */
export function allowedOrigin(): string {
	return new URL(process.env.APP_PUBLIC_URL ?? 'http://localhost').origin;
}

export type ApiReply = { status: number; data: unknown };

/** Client d'API minimal « comme le site » : en-tête client, origine, cookie de session. */
export class BackendClient {
	/** Valeur du cookie de session (jeton opaque), une fois connecté. */
	token: string | undefined;

	async call(method: string, path: string, body?: unknown): Promise<ApiReply> {
		const response = await fetch(apiUrl() + path, {
			method,
			headers: {
				Accept: 'application/ld+json',
				'X-Conventionist-Client': 'web',
				...(method === 'GET'
					? {}
					: { Origin: allowedOrigin(), 'Content-Type': 'application/json' }),
				...(this.token ? { Cookie: `${SESSION_COOKIE}=${this.token}` } : {})
			},
			...(method === 'GET' ? {} : { body: JSON.stringify(body ?? {}) })
		});
		const token = sessionTokenFrom(response.headers.getSetCookie());
		if (token !== undefined) this.token = token === '' ? undefined : token;
		const text = await response.text();
		let data: unknown;
		try {
			data = text === '' ? undefined : JSON.parse(text);
		} catch {
			data = text;
		}
		return { status: response.status, data };
	}

	/** Comme `call`, mais lève si le statut n'est pas celui attendu. */
	async expect(status: number, method: string, path: string, body?: unknown): Promise<unknown> {
		const reply = await this.call(method, path, body);
		if (reply.status !== status) {
			throw new Error(
				`${method} ${path} : statut ${reply.status} au lieu de ${status} — ${JSON.stringify(reply.data)}`
			);
		}
		return reply.data;
	}

	async login(account: RealAccount): Promise<void> {
		const first = await this.call('POST', '/api/auth/login', {
			email: account.email,
			password: account.password
		});
		if (first.status === 200) return;
		if ((first.data as { code?: string } | undefined)?.code !== 'totp_required') {
			throw new Error(`Connexion refusée (${first.status}) : ${JSON.stringify(first.data)}`);
		}
		await this.expect(200, 'POST', '/api/auth/login', {
			email: account.email,
			password: account.password,
			totpCode: await account.totp()
		});
	}

	async reauthenticate(account: RealAccount): Promise<void> {
		await this.expect(204, 'POST', '/api/auth/reauthenticate', {
			password: account.password,
			...(account.totpSecret ? { totpCode: await account.totp() } : {})
		});
	}
}

/** Jeton posé (`''` s'il est effacé) par des en-têtes `Set-Cookie`, ou `undefined` s'il n'y en a pas. */
export function sessionTokenFrom(setCookies: string[]): string | undefined {
	for (const cookie of setCookies) {
		const [pair = ''] = cookie.split(';');
		const separator = pair.indexOf('=');
		if (pair.slice(0, separator).trim() !== SESSION_COOKIE) continue;
		const value = pair.slice(separator + 1).trim();
		return value === 'deleted' ? '' : value;
	}
	return undefined;
}

function account(fields: Omit<RealAccount, 'totp'>): RealAccount {
	return {
		...fields,
		totp() {
			if (!this.totpSecret) throw new Error(`${this.email} n'a pas de second facteur.`);
			return nextTotpCode(this.totpSecret);
		}
	};
}

/** Crée un compte vérifié par la commande d'installation (il naît super-administrateur, sans TOTP). */
async function createByCommand(
	role: RealRole,
	displayName: string,
	locale: 'fr' | 'en'
): Promise<{ created: RealAccount; client: BackendClient }> {
	const email = `${role.toLowerCase()}-${randomUUID().slice(0, 13)}@e2e.invalid`;
	await run(
		'php',
		[
			'bin/console',
			'--env=test',
			'--no-interaction',
			'app:create-super-admin',
			email,
			displayName,
			`--locale=${locale}`
		],
		// Même conteneur compilé que le serveur de test (APP_DEBUG=0) ; base et cache hérités de `make e2e`.
		{
			cwd: BACKEND_DIR,
			env: { ...process.env, APP_DEBUG: '0', SUPER_ADMIN_PASSWORD: REAL_PASSWORD }
		}
	);
	const created = account({ id: '', email, displayName, password: REAL_PASSWORD, locale, role });
	const client = new BackendClient();
	await client.login(created);
	const me = (await client.expect(200, 'GET', '/api/me')) as { id: string };
	created.id = me.id;
	return { created, client };
}

/** Super-administrateur neuf, second facteur actif, et son client connecté. */
export async function createSuperAdmin(
	displayName = 'Sam Superadmin'
): Promise<{ account: RealAccount; client: BackendClient }> {
	const { created, client } = await createByCommand('superAdmin', displayName, 'fr');
	const setup = (await client.expect(200, 'POST', '/api/me/totp/setup')) as { secret: string };
	created.totpSecret = setup.secret;
	await client.expect(200, 'POST', '/api/me/totp/enable', { code: await created.totp() });
	return { account: created, client };
}

type Seeder = { account: RealAccount; client: BackendClient; reauthenticatedAt: number };
let seeder: Promise<Seeder> | undefined;
/** La ré-authentification vaut 10 minutes (SEC-24) : renouvelée avant. */
const REAUTH_VALIDITY_MS = 8 * 60 * 1000;

/** Super-administrateur de service du processus de test : il règle les rôles des comptes créés. */
async function seederClient(): Promise<BackendClient> {
	seeder ??= (async () => {
		const { account: seederAccount, client } = await createSuperAdmin('Semeur de comptes');
		await client.reauthenticate(seederAccount);
		return { account: seederAccount, client, reauthenticatedAt: Date.now() };
	})();
	const current = await seeder;
	if (Date.now() - current.reauthenticatedAt > REAUTH_VALIDITY_MS) {
		await current.client.reauthenticate(current.account);
		current.reauthenticatedAt = Date.now();
	}
	return current.client;
}

const DEFAULT_NAMES: Record<RealRole, string> = {
	superAdmin: 'Sam Superadmin',
	admin: 'Adèle Administratrice',
	participant: 'Paule Participante',
	englishSpeaker: 'Emma English'
};

/**
 * Crée un compte réel du rôle demandé. Les rôles contextuels (gestionnaire de lieu ou
 * d'évènement, responsable d'équipe) ne se créent pas ici : ils s'obtiennent en créant l'objet
 * par l'API avec un compte `admin` (FS ROL-02), ou par une invitation acceptée.
 */
export async function createAccount(
	role: RealRole,
	options: { displayName?: string } = {}
): Promise<RealAccount> {
	const displayName = options.displayName ?? DEFAULT_NAMES[role];
	if (role === 'superAdmin') return (await createSuperAdmin(displayName)).account;

	const admin = await seederClient();
	const { created } = await createByCommand(
		role,
		displayName,
		role === 'englishSpeaker' ? 'en' : 'fr'
	);
	const path = `/api/instance/users/${created.id}`;
	await admin.expect(200, 'POST', `${path}/revoke-role`, { role: 'ROLE_SUPER_ADMIN' });
	if (role === 'admin')
		await admin.expect(200, 'POST', `${path}/grant-role`, { role: 'ROLE_ADMIN' });
	// Les sessions ouvertes pendant la création ne servent plus.
	await admin.expect(200, 'POST', `${path}/revoke-sessions`);
	return created;
}

/** Ouvre une session réelle pour ce compte et rend son client (jeton dans `client.token`). */
export async function openSession(target: RealAccount): Promise<BackendClient> {
	const client = new BackendClient();
	await client.login(target);
	return client;
}
