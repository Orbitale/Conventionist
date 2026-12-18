/**
 * Colonnes de la frise (FS PROG-01) : l'arbre étage / salle / stand mis à plat, repliable. Un
 * emplacement replié représente ses sous-emplacements : leurs créneaux s'affichent dans sa colonne.
 */
import {
	ancestorsOf,
	descendantsOf,
	fullName,
	visibleRows,
	type LocationLike
} from '#lib/venues/tree.ts';
import type { SlotLike } from './overlap.ts';

export type Column = {
	id: string;
	name: string;
	/** « Rez-de-chaussée › Grande salle » : contexte de la colonne, sans son propre nom. */
	parents: string;
	fullName: string;
	level: number;
	expandable: boolean;
	expanded: boolean;
	active: boolean;
};

export type ColumnOptions = {
	collapsed?: ReadonlySet<string>;
	/** Limite à un emplacement et à ses sous-emplacements. */
	root?: string | undefined;
	/** Ne garde que les emplacements qui portent un créneau. */
	usedOnly?: boolean;
};

export function columnsOf<T extends LocationLike>(
	nodes: readonly T[],
	slots: readonly Pick<SlotLike, 'locationId'>[],
	{ collapsed = new Set(), root = undefined, usedOnly = false }: ColumnOptions = {}
): Column[] {
	const used = new Set(slots.map((slot) => slot.locationId));
	const rootNode = root ? nodes.find((node) => node.id === root) : undefined;
	const allowed = rootNode
		? new Set([rootNode.id, ...descendantsOf(nodes, rootNode.id).map((node) => node.id)])
		: undefined;
	return visibleRows(nodes, collapsed)
		.filter(({ node, expanded, hasChildren }) => {
			if (allowed && !allowed.has(node.id)) return false;
			const uses =
				used.has(node.id) ||
				(hasChildren && !expanded && descendantsOf(nodes, node.id).some(({ id }) => used.has(id)));
			// Un emplacement désactivé ne reste affiché que pour les créneaux qu'il porte encore.
			return uses || (node.active && !usedOnly);
		})
		.map(({ node, level, expanded, hasChildren }) => ({
			id: node.id,
			name: node.name,
			parents: ancestorsOf(nodes, node)
				.map((parent) => parent.name)
				.join(' › '),
			fullName: fullName(nodes, node),
			level,
			expandable: hasChildren,
			expanded,
			active: node.active
		}));
}

/** Colonne qui affiche un emplacement : la sienne, sinon celle de son ancêtre visible le plus proche. */
export function columnFor<T extends LocationLike>(
	nodes: readonly T[],
	columns: readonly Pick<Column, 'id'>[],
	locationId: string
): string | undefined {
	const visible = new Set(columns.map((column) => column.id));
	if (visible.has(locationId)) return locationId;
	const node = nodes.find((candidate) => candidate.id === locationId);
	return node
		? ancestorsOf(nodes, node)
				.reverse()
				.find((parent) => visible.has(parent.id))?.id
		: undefined;
}

/** Options d'une liste déroulante d'emplacements, dans l'ordre d'agencement, avec leur nom complet. */
export function locationOptions<T extends LocationLike>(
	nodes: readonly T[],
	keep?: string
): Array<{ value: string; label: string }> {
	return visibleRows(nodes, new Set())
		.filter(({ node }) => node.active || node.id === keep)
		.map(({ node }) => ({ value: node.id, label: fullName(nodes, node) }));
}
