/**
 * Arbre des emplacements d'un lieu : étage → salle → stand (FS LIEU-04). Fonctions pures sur la
 * liste à plat rendue par `listVenueLocations` (parcours préfixe, dans l'ordre d'agencement).
 */
export type LocationType = 'floor' | 'room' | 'booth';

export type LocationLike = {
	id: string;
	type: LocationType;
	name: string;
	position: number;
	parentId?: string | null;
	active: boolean;
};

export const FULL_NAME_SEPARATOR = ' › ';

/** Type du parent attendu ; `null` : à la racine du lieu. */
export const PARENT_TYPE: Record<LocationType, LocationType | null> = {
	floor: null,
	room: 'floor',
	booth: 'room'
};
/** Type des enfants ; `null` : un stand n'a pas d'enfant. */
export const CHILD_TYPE: Record<LocationType, LocationType | null> = {
	floor: 'room',
	room: 'booth',
	booth: null
};

export function childrenOf<T extends LocationLike>(
	nodes: readonly T[],
	parentId: string | null
): T[] {
	return nodes
		.filter((node) => (node.parentId ?? null) === parentId)
		.sort((a, b) => a.position - b.position || a.name.localeCompare(b.name));
}

export function ancestorsOf<T extends LocationLike>(nodes: readonly T[], node: T): T[] {
	const chain: T[] = [];
	let current: T | undefined = node;
	// Garde-fou contre un cycle dans des données inattendues.
	for (let depth = 0; depth < 8 && current?.parentId; depth += 1) {
		const parentId: string = current.parentId;
		current = nodes.find((candidate) => candidate.id === parentId);
		if (current) chain.unshift(current);
	}
	return chain;
}

/** Nom complet « étage › salle › stand » (FS PLAN-09). */
export function fullName<T extends LocationLike>(nodes: readonly T[], node: T): string {
	return [...ancestorsOf(nodes, node), node].map((part) => part.name).join(FULL_NAME_SEPARATOR);
}

export function descendantsOf<T extends LocationLike>(nodes: readonly T[], id: string): T[] {
	return childrenOf(nodes, id).flatMap((child) => [child, ...descendantsOf(nodes, child.id)]);
}

export type TreeRow<T extends LocationLike> = {
	node: T;
	level: number;
	/** Rang parmi ses frères, à partir de 1, et nombre de frères (`aria-posinset`, `aria-setsize`). */
	index: number;
	siblings: number;
	hasChildren: boolean;
	expanded: boolean;
};

/** Lignes visibles de l'arbre, dans l'ordre d'affichage ; les nœuds repliés cachent leurs enfants. */
export function visibleRows<T extends LocationLike>(
	nodes: readonly T[],
	collapsed: ReadonlySet<string>,
	parentId: string | null = null,
	level = 1
): TreeRow<T>[] {
	const siblings = childrenOf(nodes, parentId);
	return siblings.flatMap((node, index) => {
		const hasChildren = nodes.some((candidate) => candidate.parentId === node.id);
		const expanded = hasChildren && !collapsed.has(node.id);
		const row: TreeRow<T> = {
			node,
			level,
			index: index + 1,
			siblings: siblings.length,
			hasChildren,
			expanded
		};
		return expanded ? [row, ...visibleRows(nodes, collapsed, node.id, level + 1)] : [row];
	});
}

/** Parents possibles d'un emplacement (pour « déplacer vers… ») : tous ceux du type attendu. */
export function moveTargets<T extends LocationLike>(nodes: readonly T[], node: T): T[] {
	const type = PARENT_TYPE[node.type];
	if (type === null) return [];
	return nodes.filter((candidate) => candidate.type === type);
}

export type DropPlacement = 'before' | 'after' | 'inside';
export type Move = { parentId: string | null; position: number };

/**
 * Déplacement correspondant à un dépôt de `dragged` sur `target` (glisser-déposer, FS LIEU-04), ou
 * `undefined` si le dépôt est impossible. `position` est l'indice parmi les frères, l'emplacement
 * déplacé étant retiré de la liste (convention de `moveLocation`).
 */
export function dropMove<T extends LocationLike>(
	nodes: readonly T[],
	dragged: T,
	target: T,
	placement: DropPlacement
): Move | undefined {
	if (dragged.id === target.id) return undefined;
	if (placement === 'inside') {
		if (CHILD_TYPE[target.type] !== dragged.type) return undefined;
		const count = childrenOf(nodes, target.id).filter((node) => node.id !== dragged.id).length;
		return { parentId: target.id, position: count };
	}
	if (target.type !== dragged.type) return undefined;
	const parentId = target.parentId ?? null;
	const siblings = childrenOf(nodes, parentId).filter((node) => node.id !== dragged.id);
	const index = siblings.findIndex((node) => node.id === target.id);
	if (index < 0) return undefined;
	return { parentId, position: placement === 'before' ? index : index + 1 };
}

/** Déplacement d'un cran vers le haut (-1) ou le bas (+1) parmi les frères ; `undefined` en butée. */
export function stepMove<T extends LocationLike>(
	nodes: readonly T[],
	node: T,
	direction: -1 | 1
): Move | undefined {
	const parentId = node.parentId ?? null;
	const siblings = childrenOf(nodes, parentId);
	const index = siblings.findIndex((candidate) => candidate.id === node.id);
	const next = index + direction;
	if (index < 0 || next < 0 || next >= siblings.length) return undefined;
	return { parentId, position: next };
}
