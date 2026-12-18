/**
 * Géométrie des plans (FS PLAN-03 à PLAN-05). Toutes les coordonnées sont RELATIVES à l'image,
 * de 0 à 1 (`x` vers la droite, `y` vers le bas) : un plan garde ses éléments quand son image est
 * remplacée (PLAN-13). Fonctions pures, sans dépendance.
 */
export type Point = { x: number; y: number };
export type Box = { minX: number; minY: number; maxX: number; maxY: number };
export type Shape = 'marker' | 'polygon';

/** Bornes d'un polygone (FS PLAN-03). */
export const MIN_VERTICES = 3;
export const MAX_VERTICES = 50;
/** Pas de déplacement au clavier (FS PLAN-05) : 0,1 % et 1 % de l'image. */
export const FINE_STEP = 0.001;
export const LARGE_STEP = 0.01;

/** Arrondi à 4 décimales : précision de 0,01 % de l'image, sans bruit de virgule flottante. */
export function round(value: number): number {
	return Math.round(value * 10_000) / 10_000;
}

export function clamp01(value: number): number {
	if (Number.isNaN(value)) return 0;
	return Math.min(1, Math.max(0, value));
}

export function clampPoint(point: Point): Point {
	return { x: round(clamp01(point.x)), y: round(clamp01(point.y)) };
}

/** Boîte englobante ; `undefined` pour une liste vide. */
export function boundingBox(points: readonly Point[]): Box | undefined {
	if (points.length === 0) return undefined;
	let minX = Infinity;
	let minY = Infinity;
	let maxX = -Infinity;
	let maxY = -Infinity;
	for (const { x, y } of points) {
		if (x < minX) minX = x;
		if (y < minY) minY = y;
		if (x > maxX) maxX = x;
		if (y > maxY) maxY = y;
	}
	return { minX, minY, maxX, maxY };
}

/**
 * Point d'ancrage d'un élément (FS PLAN-07) : le point du marqueur, ou le centre de la boîte
 * englobante du polygone. C'est là que se dessine la pastille du numéro.
 */
export function anchor(points: readonly Point[]): Point {
	const box = boundingBox(points);
	if (!box) return { x: 0.5, y: 0.5 };
	return { x: (box.minX + box.maxX) / 2, y: (box.minY + box.maxY) / 2 };
}

/** Distance au tracé d'un polygone, ou au point d'un marqueur. */
function distanceToOutline(point: Point, points: readonly Point[]): number {
	return Math.min(
		...points.map((from, i) =>
			distanceToSegment(point, from, points[(i + 1) % points.length] as Point)
		)
	);
}

/** En deçà, en part de la largeur du plan, deux pastilles se gênent (28 px sur un téléphone). */
const BADGE_CLEARANCE = 0.09;
const GRID = 24;

/**
 * Où dessiner la pastille de chaque numéro. C'est l'ancrage, sauf pour un polygone dont le centre
 * tombe sur un élément plus petit (une salle et ses stands) : sa pastille va alors dans sa plus
 * grande zone libre. `ratio` = hauteur / largeur de l'image, pour mesurer de vraies distances.
 */
export function badgeAnchors(
	elements: readonly { id: string; points: readonly Point[] }[],
	ratio = 1
): Map<string, Point> {
	const scaled = elements.map(({ id, points }) => {
		const box = boundingBox(points);
		return {
			id,
			center: anchor(points),
			points: points.map(({ x, y }) => ({ x, y: y * ratio })),
			box: box && { ...box, minY: box.minY * ratio, maxY: box.maxY * ratio },
			area: box ? (box.maxX - box.minX) * (box.maxY - box.minY) : 0
		};
	});
	// Du plus petit au plus grand : c'est l'élément englobant qui cède la place.
	scaled.sort((a, b) => a.area - b.area || a.id.localeCompare(b.id));

	const placed: { points: readonly Point[]; at: Point }[] = [];
	const result = new Map<string, Point>();
	for (const { id, points, box, center } of scaled) {
		const free = (point: Point) =>
			Math.min(
				...placed.map((other) =>
					pointInPolygon(point, other.points)
						? 0
						: Math.min(distance(point, other.at), distanceToOutline(point, other.points))
				)
			);
		let at = { x: center.x, y: center.y * ratio };
		let moved = false;
		const crowded = placed.some(
			(other) => distance(at, other.at) < BADGE_CLEARANCE || pointInPolygon(at, other.points)
		);
		if (box && points.length >= MIN_VERTICES && crowded) {
			let best = 0;
			for (let row = 1; row < GRID; row++) {
				for (let column = 1; column < GRID; column++) {
					const point = {
						x: box.minX + ((box.maxX - box.minX) * column) / GRID,
						y: box.minY + ((box.maxY - box.minY) * row) / GRID
					};
					if (!pointInPolygon(point, points)) continue;
					const room = Math.min(free(point), distanceToOutline(point, points));
					if (room > best + 1e-9) {
						best = room;
						at = point;
						moved = true;
					}
				}
			}
		}
		placed.push({ points, at });
		result.set(id, moved ? { x: at.x, y: at.y / ratio } : center);
	}
	return result;
}

/** Le point est-il dans le polygone (règle pair-impair) ? Un point sur un bord compte dedans. */
export function pointInPolygon(point: Point, polygon: readonly Point[]): boolean {
	if (polygon.length < 3) return false;
	let inside = false;
	for (let i = 0, j = polygon.length - 1; i < polygon.length; j = i++) {
		const a = polygon[i] as Point;
		const b = polygon[j] as Point;
		if (distanceToSegment(point, a, b) < 1e-9) return true;
		const crosses =
			a.y > point.y !== b.y > point.y &&
			point.x < ((b.x - a.x) * (point.y - a.y)) / (b.y - a.y) + a.x;
		if (crosses) inside = !inside;
	}
	return inside;
}

export function distance(a: Point, b: Point): number {
	return Math.hypot(a.x - b.x, a.y - b.y);
}

export function distanceToSegment(point: Point, a: Point, b: Point): number {
	const dx = b.x - a.x;
	const dy = b.y - a.y;
	const lengthSquared = dx * dx + dy * dy;
	if (lengthSquared === 0) return distance(point, a);
	const t = Math.max(0, Math.min(1, ((point.x - a.x) * dx + (point.y - a.y) * dy) / lengthSquared));
	return distance(point, { x: a.x + t * dx, y: a.y + t * dy });
}

/**
 * Déplace tous les points du même vecteur, en gardant la forme ENTIÈRE dans l'image : le
 * déplacement est réduit plutôt que la forme déformée contre un bord.
 */
export function translate(points: readonly Point[], dx: number, dy: number): Point[] {
	const box = boundingBox(points);
	if (!box) return [];
	const safeDx = Math.min(1 - box.maxX, Math.max(-box.minX, dx));
	const safeDy = Math.min(1 - box.maxY, Math.max(-box.minY, dy));
	return points.map((point) => clampPoint({ x: point.x + safeDx, y: point.y + safeDy }));
}

/** Déplace un seul sommet. */
export function moveVertex(points: readonly Point[], index: number, to: Point): Point[] {
	return points.map((point, i) => (i === index ? clampPoint(to) : { ...point }));
}

/** Ajoute un sommet au milieu de l'arête qui suit `index` ; sans effet au-delà de 50 sommets. */
export function insertVertexAfter(points: readonly Point[], index: number): Point[] {
	if (points.length >= MAX_VERTICES || points.length < 2) return points.map((p) => ({ ...p }));
	const a = points[index] as Point;
	const b = points[(index + 1) % points.length] as Point;
	const middle = clampPoint({ x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 });
	return [...points.slice(0, index + 1), middle, ...points.slice(index + 1)].map((p) => ({
		...p
	}));
}

/** Retire un sommet ; sans effet si le polygone n'en a que 3. */
export function removeVertex(points: readonly Point[], index: number): Point[] {
	if (points.length <= MIN_VERTICES) return points.map((p) => ({ ...p }));
	return points.filter((_point, i) => i !== index).map((p) => ({ ...p }));
}

/** Un tracé en cours peut-il être fermé (FS PLAN-03 : 3 à 50 sommets) ? */
export function canClose(points: readonly Point[]): boolean {
	return points.length >= MIN_VERTICES && points.length <= MAX_VERTICES;
}

/** Vecteur d'une touche fléchée ; `fine` = pas de 0,1 %, sinon 1 % (FS PLAN-05). */
export function arrowDelta(key: string, fine: boolean): { dx: number; dy: number } | undefined {
	const step = fine ? FINE_STEP : LARGE_STEP;
	switch (key) {
		case 'ArrowLeft':
			return { dx: -step, dy: 0 };
		case 'ArrowRight':
			return { dx: step, dy: 0 };
		case 'ArrowUp':
			return { dx: 0, dy: -step };
		case 'ArrowDown':
			return { dx: 0, dy: step };
		default:
			return undefined;
	}
}

/** Chaîne `points` d'un `<polygon>` SVG dans un repère donné (1 × 1 par défaut). */
export function svgPoints(points: readonly Point[], width = 1, height = 1): string {
	return points.map((point) => `${round(point.x * width)},${round(point.y * height)}`).join(' ');
}

/**
 * Proportions d'image : vrai si elles diffèrent de plus de 1 % (FS PLAN-13, avertissement au
 * remplacement de l'image de fond).
 */
export function aspectRatioChanged(
	before: { width: number; height: number },
	after: { width: number; height: number }
): boolean {
	if (before.height === 0 || after.height === 0) return true;
	const a = before.width / before.height;
	const b = after.width / after.height;
	return Math.abs(a - b) / a > 0.01;
}
