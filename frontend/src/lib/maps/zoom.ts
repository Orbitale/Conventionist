/** Agrandissement du plan dans l'éditeur (FS PLAN-05) : boutons, Ctrl + molette, pincement. */
import { clamp01, distance, type Point } from './geometry.ts';

export const MIN_ZOOM = 1;
export const MAX_ZOOM = 4;
const STEPS = [1, 1.5, 2, 3, 4];

export const clampZoom = (zoom: number): number =>
	Number.isFinite(zoom) ? Math.min(MAX_ZOOM, Math.max(MIN_ZOOM, zoom)) : MIN_ZOOM;

/** Palier suivant ou précédent, y compris depuis une valeur intermédiaire laissée par un pincement. */
export function stepZoom(zoom: number, direction: 1 | -1): number {
	return direction > 0
		? (STEPS.find((step) => step > zoom) ?? MAX_ZOOM)
		: (STEPS.findLast((step) => step < zoom) ?? MIN_ZOOM);
}

type Rect = { left: number; top: number; width: number; height: number };
export type Pinch = { distance: number; zoom: number; anchor: Point };

const middle = (a: Point, b: Point): Point => ({ x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 });

/** Début du pincement (doigts en pixels de l'écran) : retient le point du plan placé entre les doigts. */
export function startPinch(a: Point, b: Point, zoom: number, plan: Rect): Pinch {
	const center = middle(a, b);
	return {
		distance: Math.max(1, distance(a, b)),
		zoom,
		anchor: {
			x: clamp01((center.x - plan.left) / Math.max(1, plan.width)),
			y: clamp01((center.y - plan.top) / Math.max(1, plan.height))
		}
	};
}

export const pinchZoom = (pinch: Pinch, a: Point, b: Point): number =>
	clampZoom((pinch.zoom * distance(a, b)) / pinch.distance);

/** Défilement à ajouter, une fois le plan redimensionné, pour garder ce point entre les doigts. */
export function pinchScroll(pinch: Pinch, a: Point, b: Point, plan: Rect): Point {
	const center = middle(a, b);
	return {
		x: plan.left + pinch.anchor.x * plan.width - center.x,
		y: plan.top + pinch.anchor.y * plan.height - center.y
	};
}
