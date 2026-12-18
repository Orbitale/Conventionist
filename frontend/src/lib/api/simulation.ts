/**
 * SIMULATION de l'API : la session (mêmes chemins, corps et codes que le contrat réel —
 * `/api/auth/login`, `/api/auth/logout`, `/api/auth/reauthenticate`, `/api/me`), pour les tests
 * qui n'ont pas besoin de vrais comptes, et la page vitrine du socle (`/api/_kit/…`, qui
 * n'existera jamais côté serveur).
 *
 * Une seule logique, sans dépendance, branchée de deux façons :
 * - MSW (`msw.ts`) : tests de composants Vitest et développement sans backend ;
 * - Playwright (`e2e/fixtures/`) : `page.route('/api/**')` devant le site construit.
 *
 * `handle()` rend `undefined` pour une requête qu'elle ne simule pas : elle part alors vers le
 * vrai backend (bout en bout) ou vers les simulations générées par orval (MSW).
 */
import {
	MOCK_ACCOUNTS,
	MOCK_PASSWORD,
	MOCK_TOTP,
	mockAccountByEmail,
	mockMeResponse,
	type MockRole
} from '../session/mock-accounts.ts';
import type { Account } from '../session/types.ts';

export type SimulatedRequest = {
	method: string;
	/** Chemin d'API, sans origine ni paramètres (`/api/me`). */
	path: string;
	query: URLSearchParams;
	/** Corps JSON déjà lu, ou `undefined`. */
	body: unknown;
};

export type SimulatedResponse = {
	status: number;
	/** Objet JSON, ou octets pour une réponse binaire. */
	body?: unknown;
	bytes?: Uint8Array;
	headers?: Record<string, string>;
};

export type KitItem = { id: string; name: string; kind: string; capacity: number; version: number };

export type ApiSimulation = {
	handle(request: SimulatedRequest): SimulatedResponse | undefined;
	/** Ouvre une session simulée sans passer par le formulaire (équivalent d'un cookie déjà posé). */
	signIn(role: MockRole | null): void;
	/** Compte de la session simulée. */
	readonly account: Account | null;
	/** Requêtes reçues, dans l'ordre (vérification du trafic dans les tests). */
	readonly requests: Array<Pick<SimulatedRequest, 'method' | 'path'>>;
	readonly items: KitItem[];
	/** Révoque la session côté « serveur » : la prochaine requête authentifiée répondra 401. */
	revokeSession(): void;
};

/** Durée de vie d'une session simulée (30 jours). */
const SESSION_LIFETIME_MS = 30 * 24 * 60 * 60 * 1000;

const KINDS = ['conference', 'atelier', 'jeu'] as const;

function seedItems(count: number): KitItem[] {
	return Array.from({ length: count }, (_unused, index) => ({
		id: `kit-${String(index + 1).padStart(3, '0')}`,
		name: `Élément ${String(index + 1).padStart(3, '0')}`,
		kind: KINDS[index % KINDS.length] ?? 'jeu',
		capacity: 10 + (index % 7) * 5,
		version: 1
	}));
}

const problem = (status: number, extra: Record<string, unknown> = {}): SimulatedResponse => ({
	status,
	body: { type: 'about:blank', title: `HTTP ${status}`, status, ...extra },
	headers: { 'content-type': 'application/problem+json' }
});

const json = (body: unknown, headers: Record<string, string> = {}): SimulatedResponse => ({
	status: 200,
	body,
	headers: { 'content-type': 'application/ld+json', ...headers }
});

/** PNG 1 × 1 transparent : image de démonstration d'`ApiImage`. */
const PIXEL = Uint8Array.from(
	atob(
		'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='
	),
	(char) => char.charCodeAt(0)
);

export function createApiSimulation(
	options: { role?: MockRole | null; itemCount?: number; now?: () => number } = {}
): ApiSimulation {
	const now = options.now ?? (() => Date.now());
	let account: Account | null = options.role ? MOCK_ACCOUNTS[options.role] : null;
	let reauthenticatedAt = Number.NEGATIVE_INFINITY;
	const items = seedItems(options.itemCount ?? 65);
	const requests: ApiSimulation['requests'] = [];

	function record(body: unknown): Record<string, unknown> {
		return typeof body === 'object' && body !== null ? (body as Record<string, unknown>) : {};
	}

	function session(request: SimulatedRequest): SimulatedResponse | undefined {
		const { method, path } = request;
		const body = record(request.body);

		if (path === '/api/me' && method === 'GET') {
			return account
				? json(mockMeResponse(account))
				: problem(401, { code: 'authentication_required' });
		}

		if (path === '/api/auth/login' && method === 'POST') {
			const candidate = mockAccountByEmail(String(body.email ?? ''));
			// Un seul message d'échec, quelle que soit la cause (SEC-09).
			if (!candidate || body.password !== MOCK_PASSWORD) {
				return problem(401, { code: 'invalid_credentials' });
			}
			const totpCode = body.totpCode ?? undefined;
			if (candidate.totpEnabled && totpCode === undefined) {
				return problem(401, { code: 'totp_required' });
			}
			if (candidate.totpEnabled && totpCode !== MOCK_TOTP) {
				return problem(401, { code: 'invalid_totp' });
			}
			account = candidate;
			reauthenticatedAt = now();
			// Site (`X-Conventionist-Client: web`) : pas de jeton dans le corps, le cookie fait foi.
			return json({
				'@type': 'Login',
				token: null,
				expiresAt: new Date(now() + SESSION_LIFETIME_MS).toISOString(),
				userId: candidate.id
			});
		}

		if (path === '/api/auth/logout' && method === 'POST') {
			account = null;
			return { status: 204 };
		}

		if (path === '/api/auth/reauthenticate' && method === 'POST') {
			if (!account) return problem(401, { code: 'authentication_required' });
			if (body.password !== MOCK_PASSWORD) return problem(401, { code: 'invalid_credentials' });
			if (account.totpEnabled && body.totpCode !== MOCK_TOTP) {
				return problem(401, { code: 'invalid_totp' });
			}
			reauthenticatedAt = now();
			return { status: 204 };
		}

		return undefined;
	}

	function validate(body: Record<string, unknown>): Array<Record<string, string>> {
		const violations: Array<Record<string, string>> = [];
		const name = typeof body.name === 'string' ? body.name.trim() : '';
		if (name === '') {
			violations.push({
				propertyPath: 'name',
				code: 'is_blank',
				message: 'This value should not be blank.'
			});
		} else if (name.length > 40) {
			violations.push({
				propertyPath: 'name',
				code: 'too_long',
				message: 'This value is too long.'
			});
		}
		if (typeof body.capacity !== 'number' || body.capacity < 1) {
			violations.push({
				propertyPath: 'capacity',
				code: 'kit_capacity_min',
				message: 'La capacité doit être au moins 1.'
			});
		}
		if (name.toLowerCase() === 'interdit') {
			// Violation sur un champ que le formulaire n'affiche pas : elle va dans le récapitulatif.
			violations.push({
				propertyPath: 'owner',
				code: 'kit_owner',
				message: 'Le propriétaire ne peut pas être modifié.'
			});
		}
		return violations;
	}

	/**
	 * Autres lectures des espaces connectés, faites par toute page (accueil, préchargement) : listes
	 * vides, le reste introuvable. Sans cela elles iraient au vrai serveur, qui ne connaît pas ce
	 * compte simulé : son 401 fermerait la session.
	 */
	function otherReads(request: SimulatedRequest): SimulatedResponse | undefined {
		const { method, path } = request;
		if (method !== 'GET' || /^\/api\/(_kit|public|auth|instance$|instance\/legal)/.test(path)) {
			return undefined;
		}
		if (!account) return problem(401, { code: 'authentication_required' });
		return /^\/api\/(me\/.+|events|venues)$/.test(path)
			? json({ member: [], totalItems: 0 })
			: problem(404);
	}

	function kit(request: SimulatedRequest): SimulatedResponse | undefined {
		const { method, path, query } = request;
		if (!path.startsWith('/api/_kit/')) return undefined;
		if (!account) return problem(401);
		const body = record(request.body);

		if (path === '/api/_kit/items' && method === 'GET') {
			let found = [...items];
			const search = (query.get('q') ?? '').toLowerCase();
			if (search !== '') found = found.filter((item) => item.name.toLowerCase().includes(search));
			const kind = query.get('kind');
			if (kind) found = found.filter((item) => item.kind === kind);
			for (const field of ['name', 'capacity'] as const) {
				const direction = query.get(`order[${field}]`);
				if (!direction) continue;
				found.sort((a, b) =>
					field === 'name' ? a.name.localeCompare(b.name) : a.capacity - b.capacity
				);
				if (direction === 'desc') found.reverse();
			}
			const pageSize = Math.min(Number(query.get('itemsPerPage') ?? '30') || 30, 100);
			const page = Math.max(Number(query.get('page') ?? '1') || 1, 1);
			return json({
				'@type': 'Collection',
				member: found.slice((page - 1) * pageSize, page * pageSize),
				totalItems: found.length
			});
		}

		if (path === '/api/_kit/items' && method === 'POST') {
			const violations = validate(body);
			if (violations.length > 0) return problem(422, { violations });
			const item: KitItem = {
				id: `kit-${String(items.length + 1).padStart(3, '0')}`,
				name: String(body.name).trim(),
				kind: typeof body.kind === 'string' ? body.kind : 'jeu',
				capacity: Number(body.capacity),
				version: 1
			};
			items.unshift(item);
			return { ...json(item), status: 201 };
		}

		const itemMatch = /^\/api\/_kit\/items\/([^/]+)$/.exec(path);
		if (itemMatch) {
			const item = items.find((candidate) => candidate.id === itemMatch[1]);
			if (!item) return problem(404);
			if (method === 'GET') return json(item);
			if (method === 'PUT') {
				// Verrou optimiste (FS RT-04) : la version lue doit être la version courante.
				if (body.version !== item.version) {
					return problem(409, { code: 'stale_object', currentVersion: item.version });
				}
				const violations = validate(body);
				if (violations.length > 0) return problem(422, { violations });
				item.name = String(body.name).trim();
				item.capacity = Number(body.capacity);
				if (typeof body.kind === 'string') item.kind = body.kind;
				item.version += 1;
				return json(item);
			}
			if (method === 'DELETE') {
				if (item.capacity >= 40) {
					return problem(409, { code: 'has_dependents', blockers: ['Séance A'] });
				}
				items.splice(items.indexOf(item), 1);
				return { status: 204 };
			}
		}

		// Un autre utilisateur modifie l'objet entre-temps : le prochain PUT sera périmé.
		const touchMatch = /^\/api\/_kit\/items\/([^/]+)\/touch$/.exec(path);
		if (touchMatch && method === 'POST') {
			const item = items.find((candidate) => candidate.id === touchMatch[1]);
			if (!item) return problem(404);
			item.version += 1;
			return json(item);
		}

		if (path === '/api/_kit/image' && method === 'GET') {
			return { status: 200, bytes: PIXEL, headers: { 'content-type': 'image/png' } };
		}

		// Réponse contenant des coordonnées de tiers : jamais mise en cache dans un navigateur.
		if (path === '/api/_kit/contacts' && method === 'GET') {
			return json(
				{ member: [{ name: 'Tiers', email: 'tiers@simulation.invalid' }], totalItems: 1 },
				{ 'X-Offline-Cache': 'deny' }
			);
		}

		// Action sensible : exige une ré-authentification de moins de 10 minutes (SEC-24).
		if (path === '/api/_kit/sensitive-action' && method === 'POST') {
			if (now() - reauthenticatedAt > 10 * 60 * 1000) {
				return problem(403, { code: 'reauthentication_required' });
			}
			return json({ done: true });
		}

		// Charge hostile : le client doit l'assainir lui-même (SEC-20).
		if (path === '/api/_kit/rich-text' && method === 'GET') {
			return json({
				html:
					'<p>Texte <strong>mis en forme</strong> et <em>inoffensif</em>.</p>' +
					'<script>window.__kitXss = 1</script>' +
					'<img src="x" onerror="window.__kitXss = 2">' +
					'<p onclick="window.__kitXss = 3">Paragraphe avec attribut</p>' +
					'<a href="javascript:window.__kitXss = 4">lien piégé</a> ' +
					'<a href="https://exemple.invalid/page">https://autre-site.invalid</a>'
			});
		}

		return problem(404);
	}

	return {
		handle(request) {
			requests.push({ method: request.method, path: request.path });
			return session(request) ?? otherReads(request) ?? kit(request);
		},
		signIn(role) {
			account = role ? MOCK_ACCOUNTS[role] : null;
			reauthenticatedAt = Number.NEGATIVE_INFINITY;
		},
		revokeSession() {
			account = null;
		},
		get account() {
			return account;
		},
		requests,
		items
	};
}
