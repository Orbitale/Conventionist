/**
 * Règles d'affichage des comptes vus par un super-administrateur (FS INST-03, INST-05, ROL-05).
 * Fonctions pures : l'API reste seule à décider (SEC-11).
 */
import type { ListUsersParams } from '#lib/api/generated/model/index.ts';
import { ListUsersRole } from '#lib/api/generated/model/listUsersRole.ts';

export const GLOBAL_ROLES = ['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'] as const;
export type GlobalRole = (typeof GLOBAL_ROLES)[number];

/** Filtres de la liste, tels qu'ils figurent dans l'URL de la page. */
export const USER_FILTERS = ['role', 'verified', 'disabled'] as const;
export const ROLE_FILTER_VALUES = Object.values(ListUsersRole);

function booleanParam(value: string | number | undefined): boolean | undefined {
	if (value === 'true') return true;
	if (value === 'false') return false;
	return undefined;
}

/**
 * Paramètres de `listUsers` à partir de ceux de la liste (`list.apiParams()`). L'API refuse tout
 * paramètre non déclaré ou mal formé (400) : une valeur d'URL inconnue est donc ignorée.
 */
export function userListParams(params: Record<string, string | number>): ListUsersParams {
	const result: ListUsersParams = {
		page: Number(params.page ?? 1),
		itemsPerPage: Number(params.itemsPerPage ?? 30)
	};
	const search = typeof params.q === 'string' ? params.q.trim().slice(0, 254) : '';
	if (search !== '') result.q = search;
	const role = ROLE_FILTER_VALUES.find((candidate) => candidate === params.role);
	if (role) result.role = role;
	const verified = booleanParam(params.verified);
	if (verified !== undefined) result.verified = verified;
	const disabled = booleanParam(params.disabled);
	if (disabled !== undefined) result.disabled = disabled;
	return result;
}

export type AccountStatus = 'disabled' | 'unverified' | 'active';

/** Un compte désactivé l'emporte sur « non vérifié » : c'est ce qui l'empêche de se connecter. */
export function accountStatus(user: { verified: boolean; disabled: boolean }): AccountStatus {
	if (user.disabled) return 'disabled';
	return user.verified ? 'active' : 'unverified';
}

export function globalRoles(user: { roles: readonly string[] }): GlobalRole[] {
	return GLOBAL_ROLES.filter((role) => user.roles.includes(role));
}

export type SuperAdminBlocker = 'unverified' | 'disabled' | 'totp';

/**
 * Ce qui empêche de donner `ROLE_SUPER_ADMIN` à ce compte (ROL-05 : vérifié, actif, second
 * facteur actif) ; l'API répond sinon 409 `super_admin_requirements`.
 */
export function superAdminBlockers(user: {
	verified: boolean;
	disabled: boolean;
	totpEnabled: boolean;
}): SuperAdminBlocker[] {
	const blockers: SuperAdminBlocker[] = [];
	if (!user.verified) blockers.push('unverified');
	if (user.disabled) blockers.push('disabled');
	if (!user.totpEnabled) blockers.push('totp');
	return blockers;
}
