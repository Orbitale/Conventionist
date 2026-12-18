/**
 * Implémentation de `SessionGateway` sur le client généré (`/api/auth/login`, `/api/auth/logout`,
 * `/api/auth/reauthenticate`, `/api/me`). Rien d'autre dans le frontend ne connaît ces opérations.
 *
 * Aucune de ces réponses n'est mise en cache (SEC-15 : jamais de réponse d'authentification).
 * Le client généré ne lève pas sur un statut d'erreur ; ses types de statut suivent l'OpenAPI, qui
 * ne déclare ni 401 ni 429 : les statuts sont donc lus comme de simples nombres.
 */
import { RateLimitError, errorFromResponse } from '#lib/api/errors.ts';
import {
	login as loginRequest,
	logout as logoutRequest,
	reauthenticate as reauthenticateRequest
} from '#lib/api/generated/endpoints/login/login.ts';
import { announceSessionChange } from '#lib/api/identity.ts';
import { getMe } from '#lib/api/generated/endpoints/me/me.ts';
import type { Account, LoginOutcome, SessionGateway } from './types.ts';

export const SESSION_PATHS = {
	me: '/api/me',
	login: '/api/auth/login',
	logout: '/api/auth/logout',
	reauthenticate: '/api/auth/reauthenticate'
} as const;

type AnyResponse = { status: number; data: unknown; headers: Headers };

function strings(value: unknown): string[] {
	return Array.isArray(value)
		? value.filter((item): item is string => typeof item === 'string')
		: [];
}

function problemCode(data: unknown): string | undefined {
	const code = (data as { code?: unknown } | null | undefined)?.code;
	return typeof code === 'string' ? code : undefined;
}

/**
 * Lit défensivement la réponse de `GET /api/me` : une réponse inattendue ne doit pas donner de
 * droits (un indicateur absent vaut « non »).
 */
export function parseAccount(raw: unknown): Account | null {
	if (typeof raw !== 'object' || raw === null) return null;
	const data = raw as Record<string, unknown>;
	if (typeof data.id !== 'string' || data.id === '') return null;

	return {
		id: data.id,
		displayName: typeof data.displayName === 'string' ? data.displayName : '',
		email: typeof data.ownEmail === 'string' ? data.ownEmail : '',
		locale: typeof data.locale === 'string' ? data.locale : '',
		roles: strings(data.roles).filter(
			(role): role is Account['roles'][number] =>
				role === 'ROLE_ADMIN' || role === 'ROLE_SUPER_ADMIN'
		),
		totpEnabled: data.totpEnabled === true,
		totpSetupRequired: data.totpSetupRequired === true,
		demoLocked: data.demoLocked === true,
		superAdmin: data.superAdmin === true,
		canCreateVenue: data.canCreateVenue === true,
		canCreateEvent: data.canCreateEvent === true,
		managesVenue: data.managesVenue === true,
		managesEvent: data.managesEvent === true,
		leadsTeam: data.leadsTeam === true,
		sessionExpiresAt: null
	};
}

export const apiSessionGateway: SessionGateway = {
	async fetchAccount() {
		const response: AnyResponse = await getMe({ offlineCache: 'skip', identityCheck: 'skip' });
		// 401 `authentication_required` (pas de session) ou `session_invalid` (expirée, révoquée).
		if (response.status === 401) return null;
		if (response.status >= 400) {
			throw errorFromResponse(response.status, response.data, response.headers);
		}
		return parseAccount(response.data);
	},

	async login({ email, password, totp }): Promise<LoginOutcome> {
		// « Appareil personnel » est un choix local (cache hors ligne) : il n'est pas envoyé à l'API.
		const response: AnyResponse = await loginRequest({
			email,
			password,
			...(totp ? { totpCode: totp } : {})
		});
		if (response.status === 429) {
			const error = errorFromResponse(response.status, response.data, response.headers);
			return {
				status: 'rate_limited',
				...(error instanceof RateLimitError && error.retryAfterSeconds !== undefined
					? { retryAfterSeconds: error.retryAfterSeconds }
					: {})
			};
		}
		if (response.status >= 400) {
			const code = problemCode(response.data);
			if (code === 'totp_required') return { status: 'totp_required' };
			// `invalid_credentials` n'apprend rien : le message unique suffit (SEC-09).
			return code && code !== 'invalid_credentials'
				? { status: 'failed', code }
				: { status: 'failed' };
		}

		// Le cookie vient de changer pour tous les onglets.
		announceSessionChange();
		// La connexion ne rend que l'échéance (et le jeton pour l'application) : le compte se lit à part.
		const account = await this.fetchAccount();
		if (!account) return { status: 'failed' };
		const expiresAt = (response.data as { expiresAt?: unknown } | undefined)?.expiresAt;
		return {
			status: 'authenticated',
			account: { ...account, sessionExpiresAt: typeof expiresAt === 'string' ? expiresAt : null }
		};
	},

	async logout() {
		const response: AnyResponse = await logoutRequest({});
		// 401 : la session n'existe déjà plus. Tout autre refus la laisse ouverte sur le serveur.
		if (response.status >= 400 && response.status !== 401) {
			throw errorFromResponse(response.status, response.data, response.headers);
		}
	},

	async reauthenticate({ password, totp }) {
		const response: AnyResponse = await reauthenticateRequest({
			password,
			...(totp ? { totpCode: totp } : {})
		});
		if (response.status === 429) {
			throw errorFromResponse(response.status, response.data, response.headers);
		}
		return response.status < 400;
	}
};
