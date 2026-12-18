/**
 * Export PNG dans un vrai navigateur (canevas 2D) : dimensions A4 à 300 ppp et pixels attendus —
 * papier blanc, image de fond, pastilles numérotées, légende.
 */
import { describe, expect, it } from 'vitest';
import { encodePng } from '#lib/venues/testing/png.ts';
import { A4_LONG, A4_SHORT, renderMapPng, type ExportMap } from './export-png.ts';

const RED: [number, number, number, number] = [255, 0, 0, 255];

const map: ExportMap = {
	name: 'Plan général',
	imageWidth: 400,
	imageHeight: 200,
	elements: [
		{
			id: 'a',
			fullName: 'Rez-de-chaussée › Grande salle',
			type: 'room',
			shape: 'marker',
			points: [{ x: 0.25, y: 0.5 }],
			number: 1
		},
		{
			id: 'b',
			fullName: 'Rez-de-chaussée › Grande salle › Stand A',
			type: 'booth',
			shape: 'polygon',
			points: [
				{ x: 0.6, y: 0.2 },
				{ x: 0.9, y: 0.2 },
				{ x: 0.9, y: 0.8 },
				{ x: 0.6, y: 0.8 }
			],
			number: 12
		}
	]
};

const types = { floor: 'étage', room: 'salle', booth: 'stand' };
const background = () =>
	new Blob([encodePng(400, 200, () => [255, 0, 0]) as BlobPart], { type: 'image/png' });

async function decode(blob: Blob) {
	const bitmap = await createImageBitmap(blob);
	const canvas = document.createElement('canvas');
	canvas.width = bitmap.width;
	canvas.height = bitmap.height;
	const context = canvas.getContext('2d', { willReadFrequently: true });
	if (!context) throw new Error('Canevas indisponible.');
	context.drawImage(bitmap, 0, 0);
	return {
		width: bitmap.width,
		height: bitmap.height,
		pixel: (x: number, y: number) =>
			Array.from(context.getImageData(Math.round(x), Math.round(y), 1, 1).data),
		/** Nombre de pixels sombres (encre) dans un rectangle. */
		ink(x: number, y: number, width: number, height: number) {
			const data = context.getImageData(
				Math.round(x),
				Math.round(y),
				Math.round(width),
				Math.round(height)
			).data;
			let count = 0;
			for (let index = 0; index < data.length; index += 4) {
				if (
					(data[index] ?? 255) < 90 &&
					(data[index + 1] ?? 255) < 90 &&
					(data[index + 2] ?? 255) < 90
				)
					count += 1;
			}
			return count;
		}
	};
}

describe('renderMapPng', () => {
	it('légende à droite : un PNG A4 paysage à 300 ppp, plan, pastilles et légende dessinés', async () => {
		const rendered = await renderMapPng(map, background(), {
			legend: 'right',
			slug: 'Maison des associations',
			types
		});
		expect(rendered.reduced).toBe(false);
		expect(rendered.files).toHaveLength(1);
		const [file] = rendered.files;
		if (!file) throw new Error('Aucun fichier.');
		expect(file.filename).toBe('plan-maison-des-associations-plan-general.png');
		expect(file.blob.type).toBe('image/png');
		expect(file.blob.size).toBeGreaterThan(10_000);

		const png = await decode(file.blob);
		expect(png.width).toBe(file.width);
		expect(png.height).toBe(file.height);
		expect(png.height).toBe(A4_SHORT);
		expect(png.width).toBeGreaterThanOrEqual(A4_LONG);

		const { layout } = rendered;
		// Papier blanc opaque dans la marge.
		expect(png.pixel(4, 4)).toEqual([255, 255, 255, 255]);
		// Image de fond : rouge, loin de tout élément.
		const { plan } = layout;
		expect(png.pixel(plan.x + plan.width * 0.05, plan.y + plan.height * 0.05)).toEqual(RED);
		// Les proportions de l'image sont conservées.
		expect(plan.width / plan.height).toBeCloseTo(2, 1);

		// Pastille du marqueur : posée sur son point, sombre, chiffre clair au centre.
		const badge = layout.badges.find((candidate) => candidate.id === 'a');
		if (!badge) throw new Error('Pastille absente.');
		expect(badge.x).toBeCloseTo(plan.x + plan.width * 0.25, 0);
		expect(badge.y).toBeCloseTo(plan.y + plan.height * 0.5, 0);
		const edge = png.pixel(badge.x - badge.radius * 0.75, badge.y);
		expect(Math.max(edge[0] ?? 255, edge[1] ?? 255, edge[2] ?? 255)).toBeLessThan(60);
		const box = badge.radius * 0.7;
		const digit = png.ink(badge.x - box, badge.y - box, box * 2, box * 2);
		// Le chiffre « 1 » (clair) occupe une partie du centre : tout n'est pas sombre.
		expect(digit).toBeLessThan(box * 2 * box * 2);
		expect(digit).toBeGreaterThan(0);

		// Polygone : contour bleu sur son premier sommet, fond teinté à l'intérieur (plus tout à fait rouge).
		const inside = png.pixel(plan.x + plan.width * 0.65, plan.y + plan.height * 0.3);
		expect(inside).not.toEqual(RED);
		expect(inside[2] ?? 0).toBeGreaterThan(20);

		// Légende à côté du plan : de l'encre à droite de l'image, aucune sur le plan lui-même.
		expect(layout.legend).toBeDefined();
		if (!layout.legend) return;
		expect(layout.legend.origin.x).toBeGreaterThan(plan.x + plan.width);
		expect(layout.legend.layout.items).toHaveLength(map.elements.length);
		expect(
			png.ink(
				layout.legend.origin.x,
				layout.legend.origin.y,
				layout.legend.layout.width,
				layout.legend.layout.height
			)
		).toBeGreaterThan(2000);
	});

	it('légende séparée : deux PNG de mêmes dimensions, le second ne porte que la légende', async () => {
		const rendered = await renderMapPng(map, background(), {
			legend: 'separate',
			slug: 'Maison des associations',
			types,
			legendTitle: 'Plan général — légende'
		});
		expect(rendered.files.map((file) => file.filename)).toEqual([
			'plan-maison-des-associations-plan-general.png',
			'plan-maison-des-associations-plan-general-legende.png'
		]);
		const [plan, legend] = await Promise.all(rendered.files.map((file) => decode(file.blob)));
		if (!plan || !legend) throw new Error('Fichiers absents.');
		expect([plan.width, plan.height]).toEqual([A4_LONG, A4_SHORT]);
		expect([legend.width, legend.height]).toEqual([A4_LONG, A4_SHORT]);
		// Page de légende : papier blanc, de l'encre, pas d'image de fond.
		expect(legend.pixel(4, 4)).toEqual([255, 255, 255, 255]);
		expect(legend.ink(0, 0, legend.width, legend.height)).toBeGreaterThan(2000);
		const { plan: rect } = rendered.layout;
		expect(legend.pixel(rect.x + rect.width * 0.05, rect.y + rect.height * 0.9)).not.toEqual(RED);
	});

	it('sans image de fond (lecture impossible) : le plan est quand même exporté', async () => {
		const rendered = await renderMapPng(map, undefined, {
			legend: 'right',
			slug: 'lieu',
			types
		});
		const png = await decode(rendered.files[0]?.blob ?? new Blob());
		expect(png.height).toBe(A4_SHORT);
		const badge = rendered.layout.badges[0];
		expect(badge).toBeDefined();
	});
});
