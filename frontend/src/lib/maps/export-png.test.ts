import { describe, expect, it } from 'vitest';
import {
	A4_LONG,
	A4_SHORT,
	BADGE_FONT,
	exportFilename,
	LEGEND_FONT,
	layoutMapExport,
	type ExportElement,
	type ExportMap
} from './export-png.ts';

const types = { floor: 'étage', room: 'salle', booth: 'stand' };

const elements: ExportElement[] = [
	{
		id: 'm1',
		number: 1,
		fullName: 'Rez-de-chaussée',
		type: 'floor',
		shape: 'marker',
		points: [{ x: 0.5, y: 0.5 }]
	},
	{
		id: 'p2',
		number: 2,
		fullName: 'Rez-de-chaussée › Grande salle',
		type: 'room',
		shape: 'polygon',
		points: [
			{ x: 0.1, y: 0.1 },
			{ x: 0.5, y: 0.1 },
			{ x: 0.5, y: 0.3 },
			{ x: 0.1, y: 0.3 }
		]
	},
	{
		id: 'm3',
		number: 123,
		fullName: 'Rez-de-chaussée › Grande salle › Stand A',
		type: 'booth',
		shape: 'marker',
		points: [{ x: 1, y: 1 }]
	}
];
const landscape: ExportMap = { name: 'Plan général', imageWidth: 1200, imageHeight: 800, elements };

describe('mise en page de l’export PNG (PLAN-10)', () => {
	it('produit au moins un A4 à 300 ppp, orienté selon l’image', () => {
		const wide = layoutMapExport(landscape, { legend: 'right', types });
		expect(wide.orientation).toBe('landscape');
		expect(wide.width).toBeGreaterThanOrEqual(A4_LONG);
		expect(wide.height).toBe(A4_SHORT);

		const tall = layoutMapExport(
			{ ...landscape, imageWidth: 800, imageHeight: 1200 },
			{ legend: 'right', types }
		);
		expect(tall.orientation).toBe('portrait');
		expect(tall.width).toBeGreaterThanOrEqual(A4_SHORT);
		expect(tall.height).toBe(A4_LONG);
	});

	it('garde les proportions de l’image et la place à gauche de la légende', () => {
		const layout = layoutMapExport(landscape, { legend: 'right', types });
		expect(layout.plan.width / layout.plan.height).toBeCloseTo(1.5, 2);
		expect(layout.legend).toBeDefined();
		expect(layout.legendPage).toBeUndefined();
		expect(layout.plan.x + layout.plan.width).toBeLessThan(layout.legend!.origin.x);
		const right = layout.legend!.origin.x + layout.legend!.layout.width;
		expect(right).toBeLessThanOrEqual(layout.width);
		expect(layout.plan.y + layout.plan.height).toBeLessThanOrEqual(layout.height);
	});

	it('pose une pastille par élément, à son point d’ancrage, chiffres ≥ 42 px', () => {
		const layout = layoutMapExport(landscape, { legend: 'right', types });
		const { plan } = layout;

		expect(layout.badges.map((badge) => badge.number)).toEqual([1, 2, 123]);
		const [marker, polygon, corner] = layout.badges;
		expect(marker).toMatchObject({
			x: Math.round(plan.x + plan.width / 2),
			y: Math.round(plan.y + plan.height / 2)
		});
		// Polygone : centre de la boîte englobante (0,3 ; 0,2).
		expect(polygon).toMatchObject({
			x: Math.round(plan.x + plan.width * 0.3),
			y: Math.round(plan.y + plan.height * 0.2)
		});
		expect(corner).toMatchObject({ x: plan.x + plan.width, y: plan.y + plan.height });
		// 0,698 em : hauteur des chiffres d'IBM Plex Sans.
		expect(BADGE_FONT * 0.698).toBeGreaterThanOrEqual(42);
		expect(marker!.fontPx).toBe(BADGE_FONT);
		// La pastille s'allonge pour trois chiffres.
		expect(corner!.width).toBeGreaterThan(marker!.width);
		expect(layout.polygons).toHaveLength(1);
		expect(layout.polygons[0]!.points[0]).toEqual({
			x: plan.x + plan.width * 0.1,
			y: plan.y + plan.height * 0.1
		});
	});

	it('légende en corps ≥ 33 px, toutes les entrées présentes', () => {
		const layout = layoutMapExport(landscape, { legend: 'right', types });
		expect(LEGEND_FONT).toBeGreaterThanOrEqual(33);
		expect(layout.legend!.fontPx).toBe(LEGEND_FONT);
		// Une seule liste, dans l'ordre des numéros, avec le nom complet et le type (PLAN-09).
		expect(layout.legend!.layout.items.map((item) => item.number)).toEqual([1, 2, 123]);
		expect(layout.legend!.layout.items[2]!.lines.join(' ')).toBe(
			'Rez-de-chaussée › Grande salle › Stand A (stand)'
		);
	});

	it('élargit la page plutôt que d’écraser le plan quand la légende est longue', () => {
		const many: ExportElement[] = Array.from({ length: 200 }, (_unused, index) => ({
			id: `b${String(index).padStart(3, '0')}`,
			number: index + 1,
			fullName: `Rez-de-chaussée › Grande salle › Stand ${index + 1}`,
			type: 'booth',
			shape: 'marker',
			points: [{ x: (index % 20) / 20, y: Math.floor(index / 20) / 10 }]
		}));
		const layout = layoutMapExport({ ...landscape, elements: many }, { legend: 'right', types });

		expect(layout.legend!.layout.columns).toBeGreaterThan(2);
		expect(layout.width).toBeGreaterThan(A4_LONG);
		expect(layout.plan.width).toBeGreaterThanOrEqual((A4_LONG - 200) / 2 - 1);
		expect(layout.legend!.layout.items).toHaveLength(200);
		for (const item of layout.legend!.layout.items) {
			expect(layout.legend!.origin.y + item.y + item.height).toBeLessThanOrEqual(layout.height);
		}
	});

	it('légende en fichier séparé : seconde page de mêmes dimensions, plan sur toute la largeur', () => {
		const beside = layoutMapExport(landscape, { legend: 'right', types });
		const separate = layoutMapExport(landscape, {
			legend: 'separate',
			types,
			legendTitle: 'Plan général — légende'
		});

		expect(separate.legend).toBeUndefined();
		expect(separate.legendPage?.title.text).toBe('Plan général — légende');
		expect(separate.plan.width).toBeGreaterThan(beside.plan.width);
		expect(separate.width).toBeGreaterThanOrEqual(A4_LONG);
	});

	it('repli à 150 ppp : tout est réduit de moitié, 1754 × 1240 px au moins', () => {
		const layout = layoutMapExport(landscape, { legend: 'right', types, scale: 0.5 });
		expect(layout.width).toBeGreaterThanOrEqual(1754);
		expect(layout.height).toBe(1240);
		expect(layout.badges[0]!.fontPx).toBe(BADGE_FONT / 2);
	});

	it('plan sans élément : pas de légende, le plan occupe la page', () => {
		const layout = layoutMapExport({ ...landscape, elements: [] }, { legend: 'right', types });
		expect(layout.legend).toBeUndefined();
		expect(layout.badges).toEqual([]);
		expect(layout.width).toBe(A4_LONG);
	});

	it('nomme le fichier plan-{slug}-{nom}.png', () => {
		expect(exportFilename('Salle des Fêtes', 'Plan général')).toBe(
			'plan-salle-des-fetes-plan-general.png'
		);
		expect(exportFilename('festival-2027', 'Étage 1 / Nord', 'legende')).toBe(
			'plan-festival-2027-etage-1-nord-legende.png'
		);
	});
});
