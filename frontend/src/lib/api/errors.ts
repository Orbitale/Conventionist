/**
 * Erreurs typées de la couche réseau (docs/ARCHITECTURE.md §3.2, §4.3).
 *
 * Le client généré par orval ne lève pas sur un statut d'erreur : il rend `{ data, status, headers }`.
 * `api()` transforme cette union en « donnée ou exception typée », ce qui est la manière normale
 * d'appeler l'API depuis une page :
 *
 *     const instance = await api(getInstance());
 */

/** Corps `application/problem+json` (RFC 9457) tel que le renvoie l'API. */
export type Problem = {
	type?: string;
	title?: string;
	status?: number;
	detail?: string;
	/** Code stable d'un conflit métier (`slot_overlap`, `session_full`, `stale_object`…). */
	code?: string;
	violations?: unknown;
	[key: string]: unknown;
};

/** Violation de validation (422) : chemin de champ, code stable, message de secours du serveur. */
export type Violation = {
	propertyPath: string;
	code: string;
	message: string;
};

export class ApiError extends Error {
	override readonly name: string = 'ApiError';
	readonly status: number;
	/** Code stable quand l'API en fournit un. */
	readonly code: string | undefined;
	readonly problem: Problem;

	constructor(status: number, problem: Problem, code?: string) {
		super(problem.detail ?? problem.title ?? `HTTP ${status}`);
		this.status = status;
		this.problem = problem;
		this.code = code ?? (typeof problem.code === 'string' ? problem.code : undefined);
	}
}

/** 400 : requête refusée (champ inconnu `unknown_field`, paramètre non déclaré…). */
export class BadRequestError extends ApiError {
	override readonly name = 'BadRequestError';
}

/** 401 : session absente, expirée ou révoquée. */
export class UnauthorizedError extends ApiError {
	override readonly name = 'UnauthorizedError';
}

/** 403 : droit insuffisant, ou ré-authentification exigée (`reauthentication_required`, SEC-24). */
export class ForbiddenError extends ApiError {
	override readonly name = 'ForbiddenError';

	get reauthenticationRequired(): boolean {
		return this.code === REAUTHENTICATION_REQUIRED;
	}
}

export class NotFoundError extends ApiError {
	override readonly name = 'NotFoundError';
}

/** 409 : conflit métier, avec un code stable et des données. */
export class ConflictError extends ApiError {
	override readonly name: string = 'ConflictError';
	readonly data: unknown;

	constructor(status: number, problem: Problem, code: string) {
		super(status, problem, code);
		// RFC 9457 : les données du conflit sont des membres du corps, à côté de `code`.
		this.data = problem;
	}
}

/** 409 `stale_object` : l'objet a changé depuis sa lecture (verrou optimiste, FS RT-04). */
export class StaleObjectError extends ConflictError {
	override readonly name = 'StaleObjectError';

	/** Version courante côté serveur, si l'API la donne. */
	get currentVersion(): number | undefined {
		const data = this.data;
		if (typeof data === 'object' && data !== null) {
			const version = (data as Record<string, unknown>).currentVersion;
			if (typeof version === 'number') return version;
		}
		return undefined;
	}
}

/** 422 : violations de validation, à rattacher aux champs du formulaire. */
export class ValidationError extends ApiError {
	override readonly name = 'ValidationError';
	readonly violations: Violation[];

	constructor(status: number, problem: Problem) {
		super(status, problem);
		this.violations = parseViolations(problem.violations);
	}
}

/** 429 : trop de requêtes ; `retryAfterSeconds` vient de l'en-tête `Retry-After`. */
export class RateLimitError extends ApiError {
	override readonly name = 'RateLimitError';
	readonly retryAfterSeconds: number | undefined;

	constructor(status: number, problem: Problem, retryAfterSeconds: number | undefined) {
		super(status, problem);
		this.retryAfterSeconds = retryAfterSeconds;
	}
}

/**
 * Aucune réponse HTTP (erreur réseau ou délai dépassé) pour une ÉCRITURE déjà émise : on ne sait
 * pas si le serveur l'a appliquée. L'application passe hors ligne (FS §4.13).
 */
export class NetworkError extends Error {
	override readonly name = 'NetworkError';
}

/**
 * Hors ligne (FS HL-02, HL-04) :
 * - `write` : écriture refusée SANS appeler le transport ;
 * - `not-cached` : lecture absente du cache → composant « non disponible hors ligne ».
 */
export class OfflineError extends Error {
	override readonly name = 'OfflineError';
	readonly reason: 'write' | 'not-cached';

	constructor(reason: 'write' | 'not-cached') {
		super(reason === 'write' ? 'Écriture impossible hors ligne' : 'Non disponible hors ligne');
		this.reason = reason;
	}
}

/**
 * Un autre onglet a changé de compte : la requête, préparée par la page d'un compte, serait partie
 * sous un autre. Elle n'a pas été envoyée.
 */
export class AccountChangedError extends Error {
	override readonly name = 'AccountChangedError';

	constructor() {
		super('Le compte connecté a changé dans un autre onglet');
	}
}

/**
 * Application : la coquille native a refusé la requête ou sa réponse (instance incompatible, fichier
 * trop volumineux, redirection vers un autre site…). `code` : codes d'erreur de `src-tauri/README.md`.
 */
export class NativeRefusalError extends Error {
	override readonly name = 'NativeRefusalError';
	readonly code: string;

	constructor(code: string, options?: ErrorOptions) {
		super(`Refus de l'application : ${code}`, options);
		this.code = code;
	}
}

export const STALE_OBJECT = 'stale_object';
export const REAUTHENTICATION_REQUIRED = 'reauthentication_required';

function parseViolations(raw: unknown): Violation[] {
	if (!Array.isArray(raw)) return [];
	const violations: Violation[] = [];
	for (const item of raw) {
		if (typeof item !== 'object' || item === null) continue;
		const { propertyPath, code, message } = item as Record<string, unknown>;
		violations.push({
			propertyPath: typeof propertyPath === 'string' ? propertyPath : '',
			code: typeof code === 'string' ? code : '',
			message: typeof message === 'string' ? message : ''
		});
	}
	return violations;
}

function parseRetryAfter(headers: Headers | undefined, now: number): number | undefined {
	const raw = headers?.get('Retry-After');
	if (!raw) return undefined;
	if (/^\d+$/.test(raw.trim())) return Number(raw);
	const date = Date.parse(raw);
	return Number.isNaN(date) ? undefined : Math.max(0, Math.ceil((date - now) / 1000));
}

function asProblem(data: unknown, status: number): Problem {
	return typeof data === 'object' && data !== null && !(data instanceof Blob)
		? (data as Problem)
		: { status };
}

/** Construit l'erreur typée d'une réponse de statut ≥ 400. */
export function errorFromResponse(
	status: number,
	data: unknown,
	headers?: Headers,
	now: number = Date.now()
): ApiError {
	const problem = asProblem(data, status);
	const code = typeof problem.code === 'string' ? problem.code : undefined;

	switch (status) {
		case 400:
			return new BadRequestError(status, problem);
		case 401:
			return new UnauthorizedError(status, problem);
		case 403:
			return new ForbiddenError(status, problem);
		case 404:
		case 410:
			return new NotFoundError(status, problem);
		case 409:
			return code === STALE_OBJECT
				? new StaleObjectError(status, problem, code)
				: new ConflictError(status, problem, code ?? 'conflict');
		case 422:
			return new ValidationError(status, problem);
		case 429:
			return new RateLimitError(status, problem, parseRetryAfter(headers, now));
		default:
			return new ApiError(status, problem);
	}
}

type ApiResult = { status: number; data: unknown; headers?: Headers };
type SuccessStatus = 200 | 201 | 202 | 203 | 204 | 205 | 206;
/** Type de la donnée d'une réponse réussie du client généré. */
export type SuccessData<R extends ApiResult> = number extends R['status']
	? // Appel écrit à la main (`HttpResponse<T>`) : le statut n'est pas un littéral.
		R['data']
	: R extends { status: SuccessStatus; data: infer D }
		? D
		: never;

/**
 * Attend un appel du client généré et rend sa donnée, ou lève l'erreur typée correspondant au
 * statut. Les erreurs `OfflineError` et `NetworkError` levées par la couche réseau traversent.
 */
export async function api<R extends ApiResult>(call: Promise<R>): Promise<SuccessData<R>> {
	const response = await call;
	if (response.status >= 400) {
		throw errorFromResponse(response.status, response.data, response.headers);
	}
	return response.data as SuccessData<R>;
}

/** Message traduisible d'une erreur : clé de `errors.json` et valeurs. */
export type ErrorMessage = { key: string; values?: Record<string, string | number> };

/**
 * Message à afficher pour une erreur quelconque (FS RT-05 : toute erreur explique quoi faire).
 * Les conflits métier ont une clé par code (`errors.conflict.<code>`), à fournir par le chantier
 * du domaine dans son fichier de traduction ; à défaut, le message générique de conflit.
 */
export function describeError(error: unknown): ErrorMessage {
	if (error instanceof OfflineError) {
		return { key: error.reason === 'write' ? 'errors.offlineWrite' : 'errors.offlineUnavailable' };
	}
	if (error instanceof AccountChangedError) return { key: 'errors.accountChanged' };
	if (error instanceof NetworkError) return { key: 'errors.network' };
	if (error instanceof NativeRefusalError) return { key: `mobile.errors.${error.code}` };
	if (error instanceof StaleObjectError) return { key: 'errors.staleObject' };
	if (error instanceof ConflictError) return { key: `errors.conflict.${error.code}` };
	if (error instanceof ValidationError) return { key: 'errors.validation' };
	if (error instanceof UnauthorizedError) return { key: 'errors.unauthorized' };
	if (error instanceof ForbiddenError) {
		return { key: error.reauthenticationRequired ? 'errors.reauthentication' : 'errors.forbidden' };
	}
	if (error instanceof NotFoundError) return { key: 'errors.notFound' };
	if (error instanceof RateLimitError) {
		return error.retryAfterSeconds === undefined
			? { key: 'errors.rateLimited' }
			: {
					key: 'errors.rateLimitedRetry',
					values: { minutes: Math.max(1, Math.ceil(error.retryAfterSeconds / 60)) }
				};
	}
	if (error instanceof BadRequestError) return { key: 'errors.badRequest' };
	if (error instanceof ApiError && error.status >= 500) return { key: 'errors.server' };
	return { key: 'errors.unknown' };
}
