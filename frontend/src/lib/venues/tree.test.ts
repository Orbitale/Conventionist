import { describe, expect, it } from 'vitest';
import {
	descendantsOf,
	dropMove,
	fullName,
	moveTargets,
	stepMove,
	visibleRows,
	type LocationLike
} from './tree.ts';

const node = (
	id: string,
	type: LocationLike['type'],
	parentId: string | null,
	position: number
): LocationLike => ({ id, type, name: id.toUpperCase(), parentId, position, active: true });

const nodes: LocationLike[] = [
	node('f1', 'floor', null, 0),
	node('r1', 'room', 'f1', 0),
	node('b1', 'booth', 'r1', 0),
	node('b2', 'booth', 'r1', 1),
	node('r2', 'room', 'f1', 1),
	node('f2', 'floor', null, 1),
	node('r3', 'room', 'f2', 0)
];
const get = (id: string) => nodes.find((candidate) => candidate.id === id)!;

describe('arbre des emplacements (LIEU-04)', () => {
	it('liste les lignes visibles avec niveau, rang et état déplié', () => {
		const rows = visibleRows(nodes, new Set());
		expect(rows.map((row) => row.node.id)).toEqual(['f1', 'r1', 'b1', 'b2', 'r2', 'f2', 'r3']);
		expect(rows[2]).toMatchObject({ level: 3, index: 1, siblings: 2, hasChildren: false });
		expect(rows[0]).toMatchObject({ level: 1, index: 1, siblings: 2, expanded: true });
	});

	it('cache les descendants d’un nœud replié', () => {
		const rows = visibleRows(nodes, new Set(['f1']));
		expect(rows.map((row) => row.node.id)).toEqual(['f1', 'f2', 'r3']);
		expect(rows[0]?.expanded).toBe(false);
	});

	it('donne le nom complet et les descendants', () => {
		expect(fullName(nodes, get('b2'))).toBe('F1 › R1 › B2');
		expect(fullName(nodes, get('f2'))).toBe('F2');
		expect(descendantsOf(nodes, 'f1').map((n) => n.id)).toEqual(['r1', 'b1', 'b2', 'r2']);
	});

	it('propose comme destinations les parents du bon type', () => {
		expect(moveTargets(nodes, get('b1')).map((n) => n.id)).toEqual(['r1', 'r2', 'r3']);
		expect(moveTargets(nodes, get('r1')).map((n) => n.id)).toEqual(['f1', 'f2']);
		expect(moveTargets(nodes, get('f1'))).toEqual([]);
	});

	it('monte et descend parmi les frères, sans dépasser les butées', () => {
		expect(stepMove(nodes, get('b1'), 1)).toEqual({ parentId: 'r1', position: 1 });
		expect(stepMove(nodes, get('b1'), -1)).toBeUndefined();
		expect(stepMove(nodes, get('f2'), -1)).toEqual({ parentId: null, position: 0 });
		expect(stepMove(nodes, get('f2'), 1)).toBeUndefined();
	});

	it('traduit un dépôt en déplacement', () => {
		// Avant ou après un frère du même type.
		expect(dropMove(nodes, get('b2'), get('b1'), 'before')).toEqual({
			parentId: 'r1',
			position: 0
		});
		expect(dropMove(nodes, get('b1'), get('b2'), 'after')).toEqual({ parentId: 'r1', position: 1 });
		// Une salle déposée après une salle d'un autre étage change d'étage.
		expect(dropMove(nodes, get('r2'), get('r3'), 'after')).toEqual({ parentId: 'f2', position: 1 });
		// Un stand déposé dans une autre salle va à la fin de celle-ci.
		expect(dropMove(nodes, get('b1'), get('r2'), 'inside')).toEqual({
			parentId: 'r2',
			position: 0
		});
	});

	it('refuse un dépôt qui casserait la hiérarchie étage → salle → stand', () => {
		expect(dropMove(nodes, get('b1'), get('f2'), 'inside')).toBeUndefined();
		expect(dropMove(nodes, get('r1'), get('b1'), 'before')).toBeUndefined();
		expect(dropMove(nodes, get('f1'), get('r3'), 'inside')).toBeUndefined();
		expect(dropMove(nodes, get('b1'), get('b1'), 'after')).toBeUndefined();
	});
});
