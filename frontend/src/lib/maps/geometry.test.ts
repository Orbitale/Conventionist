import { describe, expect, it } from 'vitest';
import {
	anchor,
	arrowDelta,
	badgeAnchors,
	aspectRatioChanged,
	boundingBox,
	canClose,
	clampPoint,
	insertVertexAfter,
	moveVertex,
	pointInPolygon,
	removeVertex,
	svgPoints,
	translate,
	type Point
} from './geometry.ts';

const square: Point[] = [
	{ x: 0.2, y: 0.2 },
	{ x: 0.6, y: 0.2 },
	{ x: 0.6, y: 0.6 },
	{ x: 0.2, y: 0.6 }
];
/** Polygone concave en « L ». */
const ell: Point[] = [
	{ x: 0, y: 0 },
	{ x: 0.4, y: 0 },
	{ x: 0.4, y: 0.2 },
	{ x: 0.2, y: 0.2 },
	{ x: 0.2, y: 0.4 },
	{ x: 0, y: 0.4 }
];

describe('point dans un polygone', () => {
	it('distingue intérieur et extérieur d’un carré', () => {
		expect(pointInPolygon({ x: 0.4, y: 0.4 }, square)).toBe(true);
		expect(pointInPolygon({ x: 0.1, y: 0.4 }, square)).toBe(false);
		expect(pointInPolygon({ x: 0.7, y: 0.7 }, square)).toBe(false);
	});

	it('compte un bord et un sommet comme intérieurs', () => {
		expect(pointInPolygon({ x: 0.2, y: 0.4 }, square)).toBe(true);
		expect(pointInPolygon({ x: 0.6, y: 0.6 }, square)).toBe(true);
	});

	it('gère un polygone concave', () => {
		expect(pointInPolygon({ x: 0.1, y: 0.3 }, ell)).toBe(true);
		expect(pointInPolygon({ x: 0.3, y: 0.1 }, ell)).toBe(true);
		expect(pointInPolygon({ x: 0.3, y: 0.3 }, ell)).toBe(false);
	});

	it('refuse un polygone de moins de 3 sommets', () => {
		expect(pointInPolygon({ x: 0.2, y: 0.2 }, square.slice(0, 2))).toBe(false);
	});
});

describe('boîte englobante et ancrage', () => {
	it('calcule la boîte englobante', () => {
		expect(boundingBox(ell)).toEqual({ minX: 0, minY: 0, maxX: 0.4, maxY: 0.4 });
		expect(boundingBox([])).toBeUndefined();
	});

	it('ancre un marqueur sur son point et un polygone au centre de sa boîte (PLAN-07)', () => {
		expect(anchor([{ x: 0.3, y: 0.7 }])).toEqual({ x: 0.3, y: 0.7 });
		const center = anchor(ell);
		expect(center.x).toBeCloseTo(0.2);
		expect(center.y).toBeCloseTo(0.2);
	});
});

describe('pastilles des numéros', () => {
	const rect = (x: number, y: number, width: number, height: number) => [
		{ x, y },
		{ x: x + width, y },
		{ x: x + width, y: y + height },
		{ x, y: y + height }
	];

	it('reste au centre quand rien ne gêne', () => {
		const at = badgeAnchors([{ id: 'salle', points: rect(0.2, 0.2, 0.4, 0.4) }], 0.66).get('salle');
		expect(at?.x).toBeCloseTo(0.4);
		expect(at?.y).toBeCloseTo(0.4);
	});

	it('écarte la pastille d’une salle de celles de ses stands, sans sortir de la salle', () => {
		const room = rect(0.04, 0.06, 0.5, 0.5);
		const stands = [
			{ id: 'a', points: rect(0.07, 0.12, 0.12, 0.13) },
			{ id: 'b', points: rect(0.23, 0.12, 0.12, 0.13) },
			{ id: 'c', points: rect(0.07, 0.35, 0.12, 0.13) },
			{ id: 'd', points: rect(0.23, 0.35, 0.12, 0.13) }
		];
		const anchors = badgeAnchors([{ id: 'salle', points: room }, ...stands], 0.66);
		const at = anchors.get('salle') ?? { x: 0, y: 0 };
		expect(pointInPolygon(at, room)).toBe(true);
		for (const stand of stands) {
			expect(anchors.get(stand.id)).toEqual(anchor(stand.points));
			expect(pointInPolygon(at, stand.points)).toBe(false);
			expect(
				Math.hypot(at.x - anchor(stand.points).x, (at.y - anchor(stand.points).y) * 0.66)
			).toBeGreaterThan(0.1);
		}
	});

	it('ne déplace jamais un marqueur, posé là par le gestionnaire', () => {
		const points = [{ x: 0.5, y: 0.5 }];
		const anchors = badgeAnchors([
			{ id: 'a', points },
			{ id: 'b', points }
		]);
		expect(anchors.get('a')).toEqual(points[0]);
		expect(anchors.get('b')).toEqual(points[0]);
	});
});

describe('déplacements', () => {
	it('borne un point à l’image et arrondit à 0,01 %', () => {
		expect(clampPoint({ x: -0.2, y: 1.4 })).toEqual({ x: 0, y: 1 });
		expect(clampPoint({ x: 0.123456, y: 0.5 })).toEqual({ x: 0.1235, y: 0.5 });
	});

	it('déplace une forme sans la déformer contre un bord', () => {
		const moved = translate(square, 0.9, -0.05);
		// Le carré (largeur 0,4) s'arrête au bord droit : sa largeur est conservée.
		expect(moved[0]).toEqual({ x: 0.6, y: 0.15 });
		expect(moved[1]).toEqual({ x: 1, y: 0.15 });
		expect(moved[2]).toEqual({ x: 1, y: 0.55 });
	});

	it('déplace aux flèches par pas de 1 % ou de 0,1 % (PLAN-05)', () => {
		expect(arrowDelta('ArrowRight', false)).toEqual({ dx: 0.01, dy: 0 });
		expect(arrowDelta('ArrowUp', true)).toEqual({ dx: 0, dy: -0.001 });
		expect(arrowDelta('Enter', false)).toBeUndefined();
		const [marker] = translate([{ x: 0.5, y: 0.5 }], 0.001, 0);
		expect(marker).toEqual({ x: 0.501, y: 0.5 });
	});

	it('déplace, ajoute et retire un sommet', () => {
		expect(moveVertex(square, 1, { x: 0.9, y: 2 })[1]).toEqual({ x: 0.9, y: 1 });

		const added = insertVertexAfter(square, 3);
		expect(added).toHaveLength(5);
		expect(added[4]).toEqual({ x: 0.2, y: 0.4 });

		expect(removeVertex(added, 4)).toEqual(square);
		// Jamais moins de 3 sommets.
		expect(removeVertex(square.slice(0, 3), 0)).toHaveLength(3);
	});

	it('plafonne un polygone à 50 sommets', () => {
		const many = Array.from({ length: 50 }, (_unused, i) => ({ x: i / 100, y: 0.5 }));
		expect(insertVertexAfter(many, 0)).toHaveLength(50);
		expect(canClose(many)).toBe(true);
		expect(canClose(many.slice(0, 2))).toBe(false);
	});
});

describe('utilitaires', () => {
	it('produit les points SVG dans le repère demandé', () => {
		expect(svgPoints(square.slice(0, 2))).toBe('0.2,0.2 0.6,0.2');
		expect(svgPoints([{ x: 0.5, y: 0.25 }], 1000, 800)).toBe('500,200');
	});

	it('signale un changement de proportions de plus de 1 % (PLAN-13)', () => {
		expect(aspectRatioChanged({ width: 1200, height: 800 }, { width: 2400, height: 1600 })).toBe(
			false
		);
		expect(aspectRatioChanged({ width: 1200, height: 800 }, { width: 1200, height: 805 })).toBe(
			false
		);
		expect(aspectRatioChanged({ width: 1200, height: 800 }, { width: 1200, height: 900 })).toBe(
			true
		);
	});
});
