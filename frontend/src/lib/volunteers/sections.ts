/** Pages de l'onglet « Bénévolat ». `managerOnly` : fermées aux responsables d'équipe (FS §3.2). */
export type VolunteerSection = { path: string; label: string; managerOnly?: boolean };

export const VOLUNTEER_SECTIONS: readonly VolunteerSection[] = [
	{ path: '/volunteers', label: 'volunteers.nav.coverage' },
	{ path: '/volunteers/planning', label: 'volunteers.nav.planning' },
	{ path: '/volunteers/today', label: 'volunteers.nav.today' },
	{ path: '/volunteers/people', label: 'volunteers.nav.people' },
	{ path: '/volunteers/wishes', label: 'volunteers.nav.wishes' },
	{ path: '/volunteers/teams', label: 'volunteers.nav.teams' },
	{ path: '/volunteers/requests', label: 'volunteers.nav.requests', managerOnly: true },
	{ path: '/volunteers/exports', label: 'volunteers.nav.exports', managerOnly: true }
];

/** Page de la section qui contient `path` ; un créneau appartient au planning, un poste aux équipes. */
export function currentVolunteerSection(path: string): string {
	if (path.startsWith('/volunteers/shifts')) return '/volunteers/planning';
	if (path.startsWith('/volunteers/posts')) return '/volunteers/teams';
	return (
		VOLUNTEER_SECTIONS.filter((page) => path === page.path || path.startsWith(`${page.path}/`)).at(
			-1
		)?.path ?? '/volunteers'
	);
}
