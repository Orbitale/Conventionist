/**
 * Session courante (FS §4.1, HL-04, HL-07, HL-08 ; SEC-15).
 *
 * État partagé du compte connecté, droits effectifs, connexion / déconnexion, purge du cache à la
 * déconnexion, à la révocation (401), à l'expiration connue et au changement de compte,
 * déconnexion possible hors ligne, démarrage hors ligne à partir de la mémoire locale.
 *
 * Trois écarts avec le serveur sont suivis et dits à la personne (`SessionNotice.svelte`) :
 * - une déconnexion qu'il n'a pas confirmée (`logoutPending`), réessayée jusqu'à ce qu'il réponde ;
 * - un compte changé dans un autre onglet (`identity.ts`) : la page est rechargée, ou gelée si une
 *   saisie est en cours (`changedElsewhere`) ;
 * - l'échéance de la session atteinte pendant l'utilisation.
 */
import { NetworkError, OfflineError } from '#lib/api/errors.ts';
import { resolveApiBaseUrl, setUnauthorizedListener } from '#lib/api/http.ts';
import {
	SESSION_MARK_KEY,
	adoptSessionMark,
	announceSessionChange,
	ensureIdentity,
	freezeRequests,
	knownSessionMark,
	readSessionMark,
	setIdentityCheck
} from '#lib/api/identity.ts';
import { getTransport } from '#lib/api/transport.ts';
import { purgeAccountPartitions } from '#lib/offline/cache.ts';
import { isOnline, onNetworkChange } from '#lib/offline/network.svelte.ts';
import { cacheInstance, setCacheAccount } from '#lib/offline/policy.ts';
import { apiSessionGateway, SESSION_PATHS } from './api-gateway.ts';
import {
	clearAccountMemo,
	hasPendingLogout,
	readAccountMemo,
	setPendingLogout,
	writeAccountMemo
} from './local-memo.ts';
import { forgetTyping, hasUnsaved, watchTyping } from '#lib/ui/form/unsaved.ts';
import { forgetPersonalState } from './personal-state.ts';
import { can as accountCan, type Right } from './rights.ts';
import type { Account, LoginInput, LoginOutcome, SessionGateway } from './types.ts';

export type SessionStatus = 'unknown' | 'anonymous' | 'authenticated';
export type SessionEvent = 'login' | 'logout' | 'expired' | 'restored';
/** Pourquoi la page, gardée pour sa saisie, ne correspond plus à la session. */
export type SessionChange = 'other-account' | 'signed-out' | 'expired';

const RETRY_FIRST_MS = 10_000;
const RETRY_MAX_MS = 5 * 60_000;
const EXPIRY_RECHECK_MS = 60 * 60_000;
/** Au-delà, `setTimeout` se déclenche tout de suite. */
const MAX_TIMEOUT_MS = 2 ** 31 - 1;

const state = $state<{
	status: SessionStatus;
	account: Account | null;
	personalDevice: boolean;
	/** Vrai si le compte vient de la mémoire locale (démarrage hors ligne), pas de l'API. */
	restoredOffline: boolean;
	logoutPending: boolean;
	changedElsewhere: SessionChange | null;
}>({
	status: 'unknown',
	account: null,
	personalDevice: false,
	restoredOffline: false,
	logoutPending: false,
	changedElsewhere: null
});

let gateway: SessionGateway = apiSessionGateway;
let loading: Promise<void> | undefined;
let stopNetworkListener: (() => void) | undefined;
let stopPageListeners: (() => void) | undefined;
let revoking: Promise<void> | undefined;
let retryTimer: ReturnType<typeof setTimeout> | undefined;
let retryDelay = RETRY_FIRST_MS;
let loggingIn = false;
let expiryTimer: ReturnType<typeof setTimeout> | undefined;
// eslint-disable-next-line svelte/prefer-svelte-reactivity -- registre interne, jamais lu par l'interface
const listeners = new Set<(event: SessionEvent) => void>();

/** Remplace la passerelle (tests, simulations). `undefined` rétablit celle de l'API. */
export function setSessionGateway(next: SessionGateway | undefined): void {
	gateway = next ?? apiSessionGateway;
}

export function getSessionGateway(): SessionGateway {
	return gateway;
}

export const session = {
	get status(): SessionStatus {
		return state.status;
	},
	get account(): Account | null {
		return state.account;
	},
	get authenticated(): boolean {
		return state.status === 'authenticated';
	},
	/** Le cache hors ligne des espaces connectés est-il actif pour ce compte (FS HL-08) ? */
	get personalDevice(): boolean {
		return state.personalDevice;
	},
	get restoredOffline(): boolean {
		return state.restoredOffline;
	},
	/** Déconnecté ici, mais le serveur n'a pas encore confirmé la fermeture de la session. */
	get logoutPending(): boolean {
		return state.logoutPending && state.status !== 'authenticated';
	},
	/** La page est gardée pour sa saisie, mais plus aucune requête de compte n'en part. */
	get changedElsewhere(): SessionChange | null {
		return state.changedElsewhere;
	},
	/** Droit effectif du compte courant (voir `rights.ts`). */
	can(right: Right): boolean {
		return accountCan(state.account, right);
	}
};

/** Abonnement aux changements de session (préchargement, notifications). */
export function onSessionChange(listener: (event: SessionEvent) => void): () => void {
	listeners.add(listener);
	return () => listeners.delete(listener);
}

function emit(event: SessionEvent): void {
	for (const listener of [...listeners]) listener(event);
}

/** Dans l'application mobile, le cache des espaces connectés est actif par défaut (FS HL-08). */
function accountCacheEnabled(personalDevice: boolean): boolean {
	return personalDevice || getTransport().client === 'app';
}

function setAuthenticated(account: Account, personalDevice: boolean, restoredOffline: boolean) {
	const cacheEnabled = accountCacheEnabled(personalDevice);
	state.account = account;
	state.personalDevice = cacheEnabled;
	state.restoredOffline = restoredOffline;
	state.status = 'authenticated';
	state.changedElsewhere = null;
	freezeRequests(false);
	setCacheAccount(account.id, cacheEnabled);
	watchExpiry();
	if (cacheEnabled) {
		writeAccountMemo({ instance: cacheInstance(), account, personalDevice: cacheEnabled });
	} else {
		clearAccountMemo();
	}
}

/** Dans l'application, les comptes des AUTRES instances gardent leur cache (FS MOB-03, SEC-20 e). */
async function purgeAccounts(): Promise<void> {
	await purgeAccountPartitions(getTransport().client === 'app' ? cacheInstance() : undefined);
}

/**
 * Purge locale : plus aucune entrée de compte dans le cache, plus de mémoire du compte ni de ce qu'il
 * a laissé dans la page. Un simple visiteur garde sa proposition commencée.
 */
async function forgetAccountLocally(): Promise<void> {
	if (state.account !== null || readAccountMemo(cacheInstance()) !== null) forgetPersonalState();
	clearTimeout(expiryTimer);
	state.changedElsewhere = null;
	freezeRequests(false);
	state.account = null;
	state.personalDevice = false;
	state.restoredOffline = false;
	state.status = 'anonymous';
	setCacheAccount(null, false);
	clearAccountMemo();
	await purgeAccounts();
}

function isExpired(account: Account, now: number): boolean {
	if (!account.sessionExpiresAt) return false;
	const expiry = Date.parse(account.sessionExpiresAt);
	return !Number.isNaN(expiry) && expiry <= now;
}

function unreachable(error: unknown): boolean {
	return error instanceof OfflineError || error instanceof NetworkError;
}

/** Garde la page et sa saisie, mais n'en laisse plus rien partir ni entrer dans le cache. */
function holdPage(reason: SessionChange): void {
	freezeRequests(true);
	setCacheAccount(null, false);
	clearTimeout(expiryTimer);
	state.changedElsewhere = reason;
}

function watchExpiry(delay?: number): void {
	clearTimeout(expiryTimer);
	const expiry = Date.parse(state.account?.sessionExpiresAt ?? '');
	if (Number.isNaN(expiry)) return;
	const wait = delay ?? Math.max(expiry - Date.now(), 0);
	expiryTimer = setTimeout(() => void checkExpiry(), Math.min(wait, MAX_TIMEOUT_MS));
}

/**
 * Échéance connue atteinte pendant l'utilisation. En ligne, le serveur tranche (horloge fausse,
 * session prolongée) ; hors ligne, même règle qu'au démarrage : les données ne sont plus montrées.
 */
async function checkExpiry(): Promise<void> {
	const account = state.account;
	if (!account || state.changedElsewhere) return;
	if (!isExpired(account, Date.now())) return watchExpiry();
	if (isOnline()) {
		try {
			const current = await gateway.fetchAccount();
			if (state.account !== account) return;
			if (current) return watchExpiry(EXPIRY_RECHECK_MS);
		} catch (error) {
			if (state.account !== account) return;
			if (!unreachable(error)) return watchExpiry(RETRY_MAX_MS);
		}
	}
	if (hasUnsaved()) {
		holdPage('expired');
		clearAccountMemo();
		await purgeAccounts();
		return;
	}
	await forgetAccountLocally();
	emit('expired');
}

/**
 * Un autre onglet a changé de session : quel compte est connecté maintenant ? Appelé par
 * `ensureIdentity`, qui recommence si la marque a encore changé pendant la vérification.
 */
async function verifyIdentity(): Promise<void> {
	if (state.status === 'unknown') return loadSession();
	const mark = readSessionMark();
	const before = state.account?.id ?? null;
	// Déconnexion faite ailleurs mais pas encore confirmée : le cookie vit encore, pas la session.
	const account = hasPendingLogout() ? null : await gateway.fetchAccount();
	if (readSessionMark() !== mark) return;
	adoptSessionMark(mark);
	state.logoutPending = hasPendingLogout();

	if (account && (before === null || account.id === before)) {
		const memo = readAccountMemo(cacheInstance());
		const known = memo?.account.id === account.id ? memo : null;
		setAuthenticated(
			{ ...account, sessionExpiresAt: known?.account.sessionExpiresAt ?? null },
			known?.personalDevice ?? false,
			false
		);
		return;
	}
	if (before === null) return;
	if (hasUnsaved()) return holdPage(account ? 'other-account' : 'signed-out');
	if (account) {
		// Page neuve : rien de l'ancien compte ne reste à l'écran ni en mémoire.
		holdPage('other-account');
		location.reload();
		return;
	}
	await forgetAccountLocally();
	emit('expired');
}
setIdentityCheck(verifyIdentity);

/**
 * Fait confirmer par le serveur une déconnexion déjà faite ici, et réessaie tant qu'il ne l'a pas
 * fait : la session y reste ouverte, et le cookie la rouvrirait.
 */
function sendPendingLogout(): Promise<void> {
	if (loggingIn) return Promise.resolve();
	revoking ??= attemptRevocation().finally(() => (revoking = undefined));
	return revoking;
}

async function attemptRevocation(): Promise<void> {
	clearTimeout(retryTimer);
	let pending = hasPendingLogout();
	if (pending && isOnline()) {
		try {
			await gateway.logout();
			setPendingLogout(false);
			pending = false;
		} catch {
			// Réseau perdu ou refus du serveur : le drapeau reste, un nouvel essai est prévu.
		}
	}
	if (!pending && gateway.revocationPending) {
		// Application : la file des révocations est native et survit à la fermeture.
		pending = await gateway.revocationPending().catch(() => state.logoutPending);
	}
	state.logoutPending = pending;
	if (pending) scheduleRevocation();
	else retryDelay = RETRY_FIRST_MS;
}

function scheduleRevocation(): void {
	clearTimeout(retryTimer);
	retryTimer = setTimeout(() => void sendPendingLogout(), retryDelay);
	retryDelay = Math.min(retryDelay * 2, RETRY_MAX_MS);
}

/** Nouvel essai demandé par la personne ; vrai si le serveur a fermé la session. */
export async function retryLogout(): Promise<boolean> {
	await sendPendingLogout();
	return !state.logoutPending;
}

async function load(): Promise<void> {
	await resolveApiBaseUrl();
	const memo = readAccountMemo(cacheInstance());

	// Une déconnexion faite hors ligne est révoquée AVANT de relire la session.
	// Dans l'application, elle ne concerne que l'ancien jeton : le démarrage n'attend pas.
	const revocation = sendPendingLogout();
	if (hasPendingLogout()) await revocation;
	if (hasPendingLogout()) {
		await forgetAccountLocally();
		return;
	}

	let account: Account | null;
	try {
		const mark = readSessionMark();
		account = await gateway.fetchAccount();
		adoptSessionMark(mark);
	} catch (error) {
		if (unreachable(error) && memo) {
			// Démarrage hors ligne : dernier compte connu, sauf si sa session a expiré depuis.
			if (isExpired(memo.account, Date.now())) {
				await forgetAccountLocally();
				emit('expired');
			} else {
				setAuthenticated(memo.account, memo.personalDevice, true);
				emit('restored');
			}
			return;
		}
		await forgetAccountLocally();
		return;
	}

	if (!account) {
		// Plus de session côté serveur (révoquée, expirée) : rien ne doit rester du compte.
		const hadAccount = memo !== null || state.account !== null;
		await forgetAccountLocally();
		if (hadAccount) emit('expired');
		return;
	}

	// Changement de compte : la partition du compte précédent disparaît (FS HL-07).
	const previousId = state.account?.id ?? memo?.account.id;
	if (previousId !== undefined && previousId !== account.id) {
		forgetPersonalState();
		setCacheAccount(null, false);
		await purgeAccounts();
	}
	const sameAccount = memo?.account.id === account.id;
	const personalDevice = sameAccount ? memo.personalDevice : false;
	// `GET /api/me` ne donne pas l'échéance de la session : celle apprise à la connexion est gardée.
	const sessionExpiresAt =
		account.sessionExpiresAt ??
		(sameAccount ? memo.account.sessionExpiresAt : state.account?.sessionExpiresAt) ??
		null;
	setAuthenticated({ ...account, sessionExpiresAt }, personalDevice, false);
}

/** Lit la session (une fois ; `force` pour relire). À attendre avant de garder une route. */
export function loadSession(force = false): Promise<void> {
	if (force) loading = undefined;
	loading ??= load();
	return loading;
}

/**
 * Démarre la session : écoute des 401 (révocation), relecture au retour du réseau, première
 * lecture. Appelé une fois par la mise en page racine.
 */
export function startSession(): Promise<void> {
	setUnauthorizedListener((path) => {
		if (state.status !== 'authenticated' || state.changedElsewhere) return;
		if (path.startsWith('/api/auth/')) return;
		void forgetAccountLocally().then(() => emit('expired'));
	});
	stopNetworkListener?.();
	stopNetworkListener = onNetworkChange((online) => {
		// Retour du réseau : révocation différée, puis vérification que la session vit toujours.
		if (online && (hasPendingLogout() || state.restoredOffline)) void loadSession(true);
		else if (online && state.logoutPending) void sendPendingLogout();
	});
	stopPageListeners?.();
	stopPageListeners = watchPage();
	return loadSession();
}

/** Autres onglets et retour sur la page : la session a pu changer sans qu'aucune requête ne parte. */
function watchPage(): (() => void) | undefined {
	if (typeof window === 'undefined' || typeof document === 'undefined') return undefined;
	const listening = new AbortController();
	const { signal } = listening;
	watchTyping(signal);
	// Un échec (réseau) est sans conséquence : la vérification est refaite avant la prochaine requête.
	const verify = () => void ensureIdentity().catch(() => undefined);
	const onReturn = () => {
		if (document.visibilityState !== 'visible') return;
		verify();
		if (state.account && isExpired(state.account, Date.now())) void checkExpiry();
	};
	window.addEventListener(
		'storage',
		(event) => {
			if (event.key === null || event.key === SESSION_MARK_KEY) verify();
			else if (!gateway.revocationPending) state.logoutPending = hasPendingLogout();
		},
		{ signal }
	);
	window.addEventListener('pageshow', onReturn, { signal });
	document.addEventListener('visibilitychange', onReturn, { signal });
	return () => listening.abort();
}

/** Connexion auprès du serveur, sans croisement avec une révocation ni avec l'ancien compte. */
async function openSession(input: LoginInput): Promise<LoginOutcome> {
	loggingIn = true;
	clearTimeout(retryTimer);
	const mark = knownSessionMark();
	const wasFrozen = state.changedElsewhere !== null;
	let opened = false;
	try {
		// La réponse d'une déconnexion en cours effacerait le cookie de la nouvelle session.
		if (!gateway.revocationPending) await revoking;
		// Entre le nouveau cookie et la lecture du compte, la page est encore celle de l'ancien.
		if (state.account) freezeRequests(true);
		const outcome = await gateway.login(input);
		opened = outcome.status === 'authenticated';
		return outcome;
	} finally {
		loggingIn = false;
		if (!opened) {
			freezeRequests(wasFrozen);
			// Cookie changé mais compte illisible : il sera vérifié avant la prochaine requête.
			if (knownSessionMark() !== mark) adoptSessionMark(null);
			if (state.logoutPending) scheduleRevocation();
		}
	}
}

export async function login(input: LoginInput): Promise<LoginOutcome> {
	const outcome = await openSession(input);
	if (outcome.status !== 'authenticated') return outcome;

	await resolveApiBaseUrl();
	const previous = readAccountMemo(cacheInstance());
	if (state.account?.id !== outcome.account.id || previous?.account.id !== outcome.account.id) {
		if (state.account) forgetPersonalState();
		// Le cache de l'ancien compte est fermé avant sa purge : une lecture en cours n'y revient pas.
		setCacheAccount(null, false);
		await purgeAccounts();
	}
	setPendingLogout(false);
	state.logoutPending = false;
	retryDelay = RETRY_FIRST_MS;
	setAuthenticated(outcome.account, input.personalDevice, false);
	loading = Promise.resolve();
	forgetTyping();
	emit('login');
	return outcome;
}

/**
 * Déconnexion, possible hors ligne (seule exception à FS HL-04) : purge locale immédiate du cache
 * du compte (et du jeton natif dans l'application), puis révocation côté serveur. Rend vrai si le
 * serveur l'a confirmée ; sinon elle reste due, est réessayée, et `session.logoutPending` le dit.
 */
export async function logout(): Promise<boolean> {
	// Le cookie est peut-être celui d'un autre compte, connecté dans un autre onglet.
	if (isOnline()) await ensureIdentity().catch(() => undefined);
	if (state.changedElsewhere) {
		location.reload();
		return true;
	}
	if (state.status !== 'authenticated') return !state.logoutPending;

	setPendingLogout(true);
	state.logoutPending = true;
	retryDelay = RETRY_FIRST_MS;
	announceSessionChange();
	await forgetAccountLocally();
	loading = Promise.resolve();
	emit('logout');

	if (gateway.forgetLocalCredentials) {
		// Application : la commande native purge le jeton et met sa révocation en file.
		await gateway.logout().catch(() => undefined);
		await gateway.forgetLocalCredentials();
		setPendingLogout(false);
	}
	await sendPendingLogout();
	return !state.logoutPending;
}

/** Tests uniquement. */
export function resetSessionForTests(): void {
	state.status = 'unknown';
	state.account = null;
	state.personalDevice = false;
	state.restoredOffline = false;
	state.logoutPending = false;
	state.changedElsewhere = null;
	clearTimeout(retryTimer);
	clearTimeout(expiryTimer);
	retryDelay = RETRY_FIRST_MS;
	loggingIn = false;
	revoking = undefined;
	freezeRequests(false);
	adoptSessionMark();
	stopPageListeners?.();
	stopPageListeners = undefined;
	loading = undefined;
	listeners.clear();
	stopNetworkListener?.();
	stopNetworkListener = undefined;
	setUnauthorizedListener(undefined);
	setCacheAccount(null, false);
	gateway = apiSessionGateway;
}

export { SESSION_PATHS };
