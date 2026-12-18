import { describe, expect, it } from 'vitest';
import { clampZoom, pinchScroll, pinchZoom, startPinch, stepZoom } from './zoom.ts';

const plan = { left: 0, top: 0, width: 400, height: 200 };

describe('zoom de l’éditeur de plans (PLAN-05)', () => {
	it('passe d’un palier à l’autre, même depuis une valeur intermédiaire', () => {
		expect(stepZoom(1, 1)).toBe(1.5);
		expect(stepZoom(1.7, 1)).toBe(2);
		expect(stepZoom(1.7, -1)).toBe(1.5);
		expect(stepZoom(4, 1)).toBe(4);
		expect(stepZoom(1, -1)).toBe(1);
		expect(clampZoom(Number.NaN)).toBe(1);
	});

	it('agrandit selon l’écart des doigts, entre 100 % et 400 %', () => {
		const pinch = startPinch({ x: 100, y: 100 }, { x: 200, y: 100 }, 1.5, plan);
		expect(pinchZoom(pinch, { x: 50, y: 100 }, { x: 250, y: 100 })).toBe(3);
		expect(pinchZoom(pinch, { x: 0, y: 100 }, { x: 900, y: 100 })).toBe(4);
		expect(pinchZoom(pinch, { x: 149, y: 100 }, { x: 150, y: 100 })).toBe(1);
	});

	it('garde entre les doigts le point du plan qui s’y trouvait', () => {
		const pinch = startPinch({ x: 100, y: 100 }, { x: 300, y: 100 }, 1, plan);
		expect(pinch.anchor).toEqual({ x: 0.5, y: 0.5 });
		// Plan doublé, doigts au même endroit : son centre est passé de (200, 100) à (400, 200).
		const doubled = { ...plan, width: 800, height: 400 };
		expect(pinchScroll(pinch, { x: 0, y: 100 }, { x: 400, y: 100 }, doubled)).toEqual({
			x: 200,
			y: 100
		});
	});

	it('supporte deux doigts au même point', () => {
		const pinch = startPinch({ x: 10, y: 10 }, { x: 10, y: 10 }, 1, plan);
		expect(pinchZoom(pinch, { x: 10, y: 10 }, { x: 10, y: 10 })).toBe(1);
	});
});
