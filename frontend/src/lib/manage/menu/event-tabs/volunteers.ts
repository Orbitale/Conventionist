import type { ManageMenuItem } from '../index.ts';

/** Ouvert aux responsables d'équipe : ils n'y voient que leurs équipes (FS BENO-01, BENO-09). */
export default [
	{ label: 'volunteers.tab', route: '/volunteers', right: 'events', order: 40 }
] satisfies ManageMenuItem[];
