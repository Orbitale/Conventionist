/**
 * Journal d'audit de l'instance (FS INST-07, SEC-12) : filtres de la page → paramètres de
 * `listAuditLogs`, et mise en forme des données d'une entrée. Les libellés des actions servent
 * aussi aux journaux d'un lieu et d'un évènement (`audit.json`).
 */
import type { ListAuditLogsParams } from '#lib/api/generated/model/index.ts';
import { translate, translateOr } from '#lib/i18n/index.ts';

/** Filtres de la liste, tels qu'ils figurent dans l'URL de la page. */
export const AUDIT_FILTERS = ['from', 'to', 'action', 'actor'] as const;

/**
 * Familles d'actions proposées dans le filtre : un préfixe terminé par un point filtre toute la
 * famille (`auth.` → connexions, échecs, déconnexions).
 */
export const ACTION_FAMILIES = [
	'auth.',
	'account.',
	'instance.',
	'invitation.',
	'super_admin.',
	'mail.',
	'password.',
	'token.',
	'venue.',
	'event.',
	'schedule.',
	'proposal.',
	'activity.',
	'registration.',
	'volunteer.',
	'badge.'
] as const;

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export function isUuid(value: unknown): value is string {
	return typeof value === 'string' && UUID.test(value);
}

/** Début (heure locale de l'appareil) du jour `AAAA-MM-JJ`, décalé de `addDays` jours. */
export function dayStart(day: unknown, addDays = 0): Date | undefined {
	const match = typeof day === 'string' ? /^(\d{4})-(\d{2})-(\d{2})$/.exec(day) : null;
	if (!match) return undefined;
	const [year, month, date] = [Number(match[1]), Number(match[2]), Number(match[3])];
	const start = new Date(year, month - 1, date + addDays);
	// Date impossible (31 février) : `Date` la reporterait au mois suivant.
	const check = new Date(year, month - 1, date);
	if (check.getMonth() !== month - 1 || check.getDate() !== date) return undefined;
	return start;
}

/**
 * Paramètres de `listAuditLogs`. La période saisie est en jours entiers, bornes comprises : `to`
 * devient le début du lendemain (borne exclue par l'API). Une valeur mal formée est ignorée
 * (l'API répondrait 422).
 */
export function auditListParams(params: Record<string, string | number>): ListAuditLogsParams {
	const result: ListAuditLogsParams = {
		page: Number(params.page ?? 1),
		itemsPerPage: Number(params.itemsPerPage ?? 30)
	};
	const from = dayStart(params.from);
	if (from) result.from = from.toISOString();
	const to = dayStart(params.to, 1);
	if (to) result.to = to.toISOString();
	if (typeof params.action === 'string' && /^[a-z_.]{1,80}$/.test(params.action)) {
		result.action = params.action;
	}
	if (isUuid(params.actor)) result.actor = params.actor;
	return result;
}

/** Libellé d'une action (`account.role_granted`) ou d'une famille (`auth.`) ; jamais le code brut. */
export function actionLabel(action: string): string {
	const key = action.endsWith('.')
		? `instance.audit.families.${action.slice(0, -1)}`
		: `audit.actions.${action.replaceAll('.', '_')}`;
	return translateOr(key, translate('audit.otherAction'));
}

export const objectLabel = (type: string): string =>
	translateOr(`audit.objects.${type}`, translate('audit.otherObject'));

/** Données d'une entrée, à plat : `[['role', 'ROLE_ADMIN'], ['fields', 'name, contactEmail']]`. */
export function dataSummary(data: unknown): Array<[string, string]> {
	if (typeof data !== 'object' || data === null || Array.isArray(data)) return [];
	return Object.entries(data).map(([key, value]) => [
		key,
		Array.isArray(value)
			? value
					.map((item) => (typeof item === 'object' ? JSON.stringify(item) : String(item)))
					.join(', ')
			: typeof value === 'object' && value !== null
				? JSON.stringify(value)
				: String(value)
	]);
}

/** Identifiant abrégé pour l'affichage (l'identifiant complet reste dans l'attribut `title`). */
export function shortId(id: string): string {
	return id.length > 13 ? `${id.slice(0, 8)}…${id.slice(-4)}` : id;
}

/** Nom de l'objet concerné, tel que journalisé ; vide s'il n'y en a pas. */
export function entryName(data: unknown): string {
	if (typeof data !== 'object' || data === null) return '';
	const { name, title } = data as Record<string, unknown>;
	return [name, title].find((text): text is string => typeof text === 'string') ?? '';
}
