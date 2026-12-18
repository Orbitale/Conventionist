/**
 * Droits effectifs d'un compte côté interface (FS §3.1, CPT-09), calculés à partir des
 * indicateurs de `GET /api/me`. Ils ne servent qu'à NE PAS MONTRER ce qui serait refusé : la seule
 * autorité est l'API, qui relit les droits à chaque requête (SEC-11).
 *
 * Droits reconnus :
 * - `account`        : tout compte connecté ;
 * - `manage`         : accès à l'espace « Organisation » (SA, AD, GL, GE ou RE) ;
 * - `instance`       : espace « Instance » (SA avec second facteur actif, CPT-10) ;
 * - `venues.create`, `events.create` : indicateurs `canCreateVenue`, `canCreateEvent` ;
 * - `venues`         : gère au moins un lieu, ou peut en créer ;
 * - `events`         : gère au moins un évènement ou une équipe, ou peut en créer ;
 * - `venue:<id>`, `event:<id>`, `team:<id>` : droit contextuel sur un objet (FS ROL-01). L'API ne
 *   liste pas les objets gérés : la réponse est « ce compte gère-t-il AU MOINS UN objet de ce
 *   genre ? ». Pour un objet précis, c'est sa lecture qui tranche (404 → page introuvable).
 */
import type { Account } from './types.ts';

export type Right =
	| 'account'
	| 'manage'
	| 'instance'
	| 'venues'
	| 'events'
	| 'venues.create'
	| 'events.create'
	| `venue:${string}`
	| `event:${string}`
	| `team:${string}`;

/** Super-administrateur utilisable : rôle global ET second facteur actif (SEC-26). */
export function isSuperAdmin(account: Account | null): boolean {
	return account?.superAdmin === true;
}

export function can(account: Account | null, right: Right): boolean {
	if (!account) return false;

	switch (right) {
		case 'account':
			return true;
		case 'instance':
			return isSuperAdmin(account);
		case 'venues.create':
			return account.canCreateVenue;
		case 'events.create':
			return account.canCreateEvent;
		case 'venues':
			return account.canCreateVenue || account.managesVenue;
		case 'events':
			return account.canCreateEvent || account.managesEvent || account.leadsTeam;
		case 'manage':
			return (
				isSuperAdmin(account) ||
				account.canCreateVenue ||
				account.canCreateEvent ||
				account.managesVenue ||
				account.managesEvent ||
				account.leadsTeam
			);
	}

	// Un SA agit comme gestionnaire de tout (FS ROL-06).
	if (isSuperAdmin(account)) return true;
	const kind = right.slice(0, right.indexOf(':'));
	if (kind === 'venue') return account.managesVenue;
	if (kind === 'event') return account.managesEvent;
	if (kind === 'team') return account.leadsTeam;
	return false;
}

/** Un SA sans second facteur actif ne peut utiliser aucune fonction d'instance (FS CPT-10). */
export function needsTotpSetup(account: Account | null): boolean {
	return account?.totpSetupRequired === true;
}
