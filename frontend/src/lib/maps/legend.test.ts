import { describe, expect, it } from 'vitest';
import {
	approximateMeasure,
	layoutLegend,
	sortLegend,
	wrapText,
	type LegendEntry,
	type LegendLayoutOptions
} from './legend.ts';

const entries: LegendEntry[] = [
	{ id: 'e3', number: 3, fullName: 'Rez-de-chaussée › Grande salle › Stand A', type: 'booth' },
	{ id: 'e1', number: 1, fullName: 'Rez-de-chaussée', type: 'floor' },
	{ id: 'e4', number: 4, fullName: 'Rez-de-chaussée › Grande salle › Stand B', type: 'booth' },
	{ id: 'e2', number: 2, fullName: 'Rez-de-chaussée › Grande salle', type: 'room' }
];

const options: LegendLayoutOptions = {
	height: 600,
	columnWidth: 700,
	columnGap: 40,
	fontPx: 36,
	badgePx: 64,
	types: { floor: 'étage', room: 'salle', booth: 'stand' }
};

describe('ordre de la légende (PLAN-09)', () => {
	it('une seule liste triée par numéro : étage, puis sa salle, puis ses stands', () => {
		expect(sortLegend(entries).map((entry) => entry.fullName)).toEqual([
			'Rez-de-chaussée',
			'Rez-de-chaussée › Grande salle',
			'Rez-de-chaussée › Grande salle › Stand A',
			'Rez-de-chaussée › Grande salle › Stand B'
		]);
		expect(sortLegend([])).toEqual([]);
	});

	it('suit les numéros même s’ils ne suivent pas le type (numéros manuels, deux étages)', () => {
		const mixed: LegendEntry[] = [
			{ id: 'd', number: 4, fullName: 'Étage 1', type: 'floor' },
			{ id: 'a', number: 1, fullName: 'Étage 0', type: 'floor' },
			{ id: 'c', number: 3, fullName: 'Étage 0 › Hall › Stand', type: 'booth' },
			{ id: 'b', number: 2, fullName: 'Étage 0 › Hall', type: 'room' }
		];
		expect(sortLegend(mixed).map((entry) => entry.type)).toEqual([
			'floor',
			'room',
			'booth',
			'floor'
		]);
		// L'entrée n'est pas modifiée.
		expect(mixed[0]?.id).toBe('d');
	});
});

describe('coupure des lignes', () => {
	it('coupe aux espaces sans dépasser la largeur', () => {
		const lines = wrapText('Rez-de-chaussée › Grande salle › Stand A', 400, 36, approximateMeasure);
		expect(lines.length).toBeGreaterThan(1);
		for (const line of lines) expect(approximateMeasure(line, 36)).toBeLessThanOrEqual(400);
		expect(lines.join(' ')).toBe('Rez-de-chaussée › Grande salle › Stand A');
	});

	it('coupe un mot plus large que la colonne', () => {
		const lines = wrapText('A'.repeat(40), 200, 36, approximateMeasure);
		expect(lines.length).toBeGreaterThan(1);
		expect(lines.join('')).toBe('A'.repeat(40));
	});
});

describe('mise en page de la légende (PLAN-10)', () => {
	it('place une entrée par élément, dans l’ordre des numéros, avec son type', () => {
		const layout = layoutLegend(entries, { ...options, height: 5000 });

		expect(layout.columns).toBe(1);
		expect(layout.items.map((item) => item.number)).toEqual([1, 2, 3, 4]);
		expect(layout.items[1]?.lines.join(' ')).toBe('Rez-de-chaussée › Grande salle (salle)');
		// Les éléments se suivent sans se chevaucher.
		for (let i = 1; i < layout.items.length; i += 1) {
			const previous = layout.items[i - 1]!;
			expect(layout.items[i]!.y).toBeGreaterThanOrEqual(previous.y + previous.height);
		}
		expect(layout.width).toBe(700);
		expect(layout.height).toBeLessThanOrEqual(5000);
	});

	it('passe à la colonne suivante sans couper une entrée', () => {
		const many: LegendEntry[] = Array.from({ length: 30 }, (_unused, index) => ({
			id: `b${index}`,
			number: index + 1,
			fullName: `Étage › Salle › Stand ${index + 1}`,
			type: 'booth'
		}));
		const layout = layoutLegend(many, options);

		expect(layout.columns).toBeGreaterThan(1);
		expect(layout.width).toBe(layout.columns * 700 + (layout.columns - 1) * 40);
		for (const item of layout.items) {
			expect(item.y + item.height, `élément en ${item.column}`).toBeLessThanOrEqual(600);
			expect(item.x).toBe(item.column * 740);
		}
		expect(layout.items.map((item) => item.number)).toEqual(many.map((entry) => entry.number));
	});

	it('réserve la place de la pastille et coupe les noms longs', () => {
		const layout = layoutLegend(
			[
				{
					id: 'long',
					number: 12,
					fullName: 'Premier étage › Salle des associations partenaires › Stand numéro douze',
					type: 'booth'
				}
			],
			{ ...options, columnWidth: 500 }
		);
		const entry = layout.items[0]!;
		expect(entry.lines.length).toBeGreaterThan(1);
		expect(entry.textX).toBe(64 + Math.round(36 * 0.45));
		expect(entry.height).toBe(entry.lines.length * layout.lineHeight);
	});

	it('rend une mise en page vide sans élément', () => {
		expect(layoutLegend([], options)).toMatchObject({ items: [], columns: 0, width: 0, height: 0 });
	});
});
