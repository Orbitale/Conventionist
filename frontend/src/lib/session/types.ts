/**
 * Types de la session. Le compte est celui de `GET /api/me` (client généré, `MeJsonld`) : seuls
 * `email` (renommage de `ownEmail`), `roles` (restreint aux rôles globaux stockés) et
 * `sessionExpiresAt` (échéance donnée par la connexion) sont ajoutés ici.
 *
 * Tout le frontend passe par l'interface étroite `SessionGateway` : `api-gateway.ts` appelle le
 * client généré, les tests et simulations peuvent en brancher une autre.
 */
import type { MeJsonld } from '#lib/api/generated/model/index.ts';

export type GlobalRole = 'ROLE_ADMIN' | 'ROLE_SUPER_ADMIN';

/**
 * Indicateurs de menu renvoyés par l'API (FS CPT-07, CPT-09). Le contrat ne donne PAS la liste
 * des objets gérés : un droit sur un objet précis se vérifie en lisant cet objet (404 sinon).
 */
export type AccountFlags = Pick<
	MeJsonld,
	'superAdmin' | 'canCreateVenue' | 'canCreateEvent' | 'managesVenue' | 'managesEvent' | 'leadsTeam'
>;

export type Account = Pick<
	MeJsonld,
	'id' | 'displayName' | 'locale' | 'totpEnabled' | 'totpSetupRequired' | 'demoLocked'
> &
	AccountFlags & {
		/** Adresse du compte (`ownEmail` de l'API : montrée à son seul titulaire). */
		email: string;
		roles: GlobalRole[];
		/** Échéance absolue de la session (ISO 8601), connue à la connexion (SEC-15). */
		sessionExpiresAt?: string | null;
	};

export type LoginInput = {
	email: string;
	password: string;
	/** Code TOTP ou code de secours, demandé dans un second temps (FS CPT-10). */
	totp?: string;
	/** Choix « appareil personnel » : active le cache hors ligne des espaces connectés (FS HL-08). */
	personalDevice: boolean;
};

export type LoginOutcome =
	| { status: 'authenticated'; account: Account }
	/** Le mot de passe est bon, le second facteur est attendu. */
	| { status: 'totp_required' }
	/**
	 * Un seul message d'échec pour un identifiant ou un mot de passe faux (SEC-09). `code` porte le
	 * motif que l'API ne donne qu'APRÈS un mot de passe correct : `invalid_totp`,
	 * `email_not_verified`, `account_disabled`.
	 */
	| { status: 'failed'; code?: string }
	| { status: 'rate_limited'; retryAfterSeconds?: number };

export type ReauthInput = { password: string; totp?: string };

export interface SessionGateway {
	/** Compte de la session en cours, ou `null` sans session (401). Lève si le réseau ne répond pas. */
	fetchAccount(): Promise<Account | null>;
	login(input: LoginInput): Promise<LoginOutcome>;
	/** Révocation côté serveur de la session en cours. Lève si le serveur ne l'a pas confirmée. */
	logout(): Promise<void>;
	/** Ré-authentification (SEC-24) ; rend faux si le mot de passe ou le code est refusé. */
	reauthenticate(input: ReauthInput): Promise<boolean>;
	/**
	 * Application mobile : efface immédiatement le jeton conservé côté natif (déconnexion hors
	 * ligne, FS HL-04). Sans objet dans le navigateur (cookie `HttpOnly`).
	 */
	forgetLocalCredentials?(): Promise<void>;
	/**
	 * Application mobile : envoie les révocations en attente et dit s'il en reste une pour cette
	 * instance. La file est native ; dans le navigateur, elle est tenue par `session.svelte.ts`.
	 */
	revocationPending?(): Promise<boolean>;
}
