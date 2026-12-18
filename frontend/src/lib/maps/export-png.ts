/**
 * Export PNG d'un plan avec ses numéros et sa légende (FS PLAN-10, A11Y-08), dessiné par le
 * navigateur sur un canevas 2D.
 *
 * - `layoutMapExport()` est PURE (données → rectangles, pastilles, légende) et testée sans canevas ;
 * - `drawMapExport()` dessine une mise en page sur un contexte 2D ;
 * - `renderMapPng()` produit le ou les PNG ; `exportMapPng()` les enregistre par `saveFile`.
 *
 * Dimensions : A4 à 300 ppp (3508 × 2480 px au moins), orientation selon l'image ; repli à 150 ppp
 * si l'appareil ne sait pas produire ce canevas. Numéros en pastille : chiffres ≥ 42 px, blanc sur
 * noir (contraste 18:1), liseré blanc de 4 px cerné de sombre. Légende en corps ≥ 33 px.
 */
import { saveFile } from '#lib/api/files.ts';
import { anchor, badgeAnchors, type Point, type Shape } from './geometry.ts';
import {
	approximateMeasure,
	layoutLegend,
	type LegendLayout,
	type LocationType,
	type Measure
} from './legend.ts';

export type ExportElement = {
	id: string;
	number: number;
	fullName: string;
	type: LocationType;
	shape: Shape;
	points: readonly Point[];
};

export type ExportMap = {
	name: string;
	imageWidth: number;
	imageHeight: number;
	elements: readonly ExportElement[];
};

/** `right` : légende à droite du plan ; `separate` : second PNG de mêmes dimensions. */
export type LegendPlacement = 'right' | 'separate';

export type ExportLayoutOptions = {
	legend: LegendPlacement;
	/** 1 = 300 ppp ; 0,5 = repli à 150 ppp. */
	scale?: number;
	/** Types d'emplacement traduits, repris dans chaque ligne de la légende. */
	types: Record<LocationType, string>;
	/** Titre de la page de légende séparée. */
	legendTitle?: string;
	measure?: Measure;
};

/** A4 à 300 ppp. */
export const A4_LONG = 3508;
export const A4_SHORT = 2480;
/** Corps, à 300 ppp. Chiffres d'IBM Plex Sans : 0,698 em de haut → 62 px donnent 43 px. */
export const BADGE_FONT = 62;
export const BADGE_RADIUS = 56;
export const BADGE_RING = 4;
export const LEGEND_FONT = 36;
export const TITLE_FONT = 64;
const MARGIN = 100;
const LEGEND_COLUMN = 760;
const LEGEND_GAP = 56;
const LEGEND_BADGE = 124;
const FONT_FAMILY = '"IBM Plex Sans", "Helvetica Neue", Arial, sans-serif';

export const COLORS = {
	paper: '#ffffff',
	ink: '#161616',
	badge: '#161616',
	badgeText: '#ffffff',
	ring: '#ffffff',
	polygonStroke: '#0043ce',
	polygonFill: 'rgba(15, 98, 254, 0.18)',
	frame: '#8d8d8d'
} as const;

export type Rect = { x: number; y: number; width: number; height: number };

export type BadgeLayout = {
	id: string;
	number: number;
	/** Centre de la pastille. */
	x: number;
	y: number;
	radius: number;
	/** Largeur totale : la pastille s'allonge au-delà de 2 chiffres. */
	width: number;
	fontPx: number;
};

export type PageLegend = { origin: { x: number; y: number }; layout: LegendLayout; fontPx: number };

export type ExportLayout = {
	width: number;
	height: number;
	scale: number;
	orientation: 'landscape' | 'portrait';
	title: { text: string; x: number; y: number; fontPx: number };
	/** Rectangle de l'image de fond. */
	plan: Rect;
	polygons: Array<{ id: string; points: Point[] }>;
	badges: BadgeLayout[];
	/** Légende sur la page du plan (`right`). */
	legend: PageLegend | undefined;
	/** Page de légende séparée (`separate`), de mêmes dimensions que la page du plan. */
	legendPage:
		(PageLegend & { title: { text: string; x: number; y: number; fontPx: number } }) | undefined;
};

function badgeWidth(number: number, radius: number, fontPx: number): number {
	const digits = String(number).length;
	return Math.max(radius * 2, Math.round(digits * fontPx * 0.62 + fontPx * 0.7));
}

/** Mise en page de l'export : fonction pure, sans canevas. */
export function layoutMapExport(map: ExportMap, options: ExportLayoutOptions): ExportLayout {
	const scale = options.scale ?? 1;
	const px = (value: number) => Math.round(value * scale);
	const measure = options.measure ?? approximateMeasure;
	const orientation = map.imageWidth >= map.imageHeight ? 'landscape' : 'portrait';
	const baseWidth = px(orientation === 'landscape' ? A4_LONG : A4_SHORT);
	const height = px(orientation === 'landscape' ? A4_SHORT : A4_LONG);
	const margin = px(MARGIN);
	const titleFont = px(TITLE_FONT);
	const top = margin + Math.round(titleFont * 1.6);
	const contentHeight = height - top - margin;
	const legendFont = px(LEGEND_FONT);
	const gap = px(LEGEND_GAP);

	const legendLayout = layoutLegend(map.elements, {
		height: contentHeight,
		columnWidth: px(LEGEND_COLUMN),
		columnGap: gap,
		fontPx: legendFont,
		badgePx: px(LEGEND_BADGE),
		measure,
		types: options.types
	});

	// Le plan garde au moins la moitié de la largeur utile d'une page A4 : au besoin la page s'élargit.
	const planMinWidth = Math.round((baseWidth - 2 * margin) / 2);
	let width = baseWidth;
	if (legendLayout.columns > 0) {
		width =
			options.legend === 'right'
				? Math.max(baseWidth, 2 * margin + planMinWidth + gap + legendLayout.width)
				: Math.max(baseWidth, 2 * margin + legendLayout.width);
	}

	const besideLegend = options.legend === 'right' && legendLayout.columns > 0;
	const boxWidth = width - 2 * margin - (besideLegend ? gap + legendLayout.width : 0);
	const ratio = Math.min(boxWidth / map.imageWidth, contentHeight / map.imageHeight);
	const planWidth = Math.round(map.imageWidth * ratio);
	const planHeight = Math.round(map.imageHeight * ratio);
	const plan: Rect = {
		x: margin + Math.round((boxWidth - planWidth) / 2),
		y: top,
		width: planWidth,
		height: planHeight
	};
	const toPage = (point: Point): Point => ({
		x: plan.x + point.x * plan.width,
		y: plan.y + point.y * plan.height
	});

	const radius = px(BADGE_RADIUS);
	const badgeFont = px(BADGE_FONT);
	const sorted = [...map.elements].sort((a, b) => a.number - b.number || a.id.localeCompare(b.id));
	const title = { text: map.name, x: margin, y: margin + titleFont, fontPx: titleFont };
	const anchors = badgeAnchors(map.elements, map.imageHeight / map.imageWidth);

	return {
		width,
		height,
		scale,
		orientation,
		title,
		plan,
		polygons: sorted
			.filter((element) => element.shape === 'polygon' && element.points.length >= 3)
			.map((element) => ({ id: element.id, points: element.points.map(toPage) })),
		badges: sorted.map((element) => {
			const center = toPage(anchors.get(element.id) ?? anchor(element.points));
			return {
				id: element.id,
				number: element.number,
				x: Math.round(center.x),
				y: Math.round(center.y),
				radius,
				width: badgeWidth(element.number, radius, badgeFont),
				fontPx: badgeFont
			};
		}),
		legend: besideLegend
			? {
					origin: { x: margin + boxWidth + gap, y: top },
					layout: legendLayout,
					fontPx: legendFont
				}
			: undefined,
		legendPage:
			options.legend === 'separate' && legendLayout.columns > 0
				? {
						origin: { x: margin, y: top },
						layout: legendLayout,
						fontPx: legendFont,
						title: { ...title, text: options.legendTitle ?? map.name }
					}
				: undefined
	};
}

type Context2D = CanvasRenderingContext2D | OffscreenCanvasRenderingContext2D;

const font = (px: number, weight: 400 | 600) => `${weight} ${px}px ${FONT_FAMILY}`;

function pill(context: Context2D, x: number, y: number, width: number, radius: number): void {
	const half = width / 2;
	context.beginPath();
	context.moveTo(x - half + radius, y - radius);
	context.lineTo(x + half - radius, y - radius);
	context.arc(x + half - radius, y, radius, -Math.PI / 2, Math.PI / 2);
	context.lineTo(x - half + radius, y + radius);
	context.arc(x - half + radius, y, radius, Math.PI / 2, (3 * Math.PI) / 2);
	context.closePath();
}

function drawBadge(
	context: Context2D,
	badge: { x: number; y: number; width: number; radius: number; fontPx: number; number: number },
	scale: number
): void {
	const ring = Math.max(2, Math.round(BADGE_RING * scale));
	// Cerne sombre, liseré blanc de 4 px, puis pastille : lisible sur fond clair comme sombre.
	context.fillStyle = COLORS.ink;
	pill(context, badge.x, badge.y, badge.width + 2 * ring + 4, badge.radius + ring + 2);
	context.fill();
	context.fillStyle = COLORS.ring;
	pill(context, badge.x, badge.y, badge.width + 2 * ring, badge.radius + ring);
	context.fill();
	context.fillStyle = COLORS.badge;
	pill(context, badge.x, badge.y, badge.width, badge.radius);
	context.fill();

	context.fillStyle = COLORS.badgeText;
	context.font = font(badge.fontPx, 600);
	context.textAlign = 'center';
	context.textBaseline = 'alphabetic';
	// Les chiffres font 0,698 em de haut : on les centre sur leur hauteur réelle.
	context.fillText(String(badge.number), badge.x, badge.y + badge.fontPx * 0.349);
}

function drawLegend(context: Context2D, legend: PageLegend): void {
	const { origin, layout, fontPx } = legend;
	for (const item of layout.items) {
		const x = origin.x + item.x;
		const y = origin.y + item.y;
		context.textBaseline = 'alphabetic';
		const radius = Math.round(layout.lineHeight * 0.52);
		const width = badgeWidth(item.number, radius, fontPx);
		const firstLine = y + layout.lineHeight / 2;
		drawBadgePlain(context, x + width / 2, firstLine, width, radius, fontPx, item.number);
		context.fillStyle = COLORS.ink;
		context.font = font(fontPx, 400);
		context.textAlign = 'left';
		item.lines.forEach((line, index) => {
			context.fillText(
				line,
				origin.x + item.textX,
				y + index * layout.lineHeight + layout.lineHeight / 2 + fontPx * 0.349
			);
		});
	}
}

function drawBadgePlain(
	context: Context2D,
	x: number,
	y: number,
	width: number,
	radius: number,
	fontPx: number,
	number: number
): void {
	context.fillStyle = COLORS.badge;
	pill(context, x, y, width, radius);
	context.fill();
	context.fillStyle = COLORS.badgeText;
	context.font = font(fontPx, 600);
	context.textAlign = 'center';
	context.textBaseline = 'alphabetic';
	context.fillText(String(number), x, y + fontPx * 0.349);
}

function drawTitle(context: Context2D, title: ExportLayout['title']): void {
	context.fillStyle = COLORS.ink;
	context.font = font(title.fontPx, 600);
	context.textAlign = 'left';
	context.textBaseline = 'alphabetic';
	context.fillText(title.text, title.x, title.y);
}

/** Dessine la page du plan (`plan`) ou la page de légende séparée (`legend`). */
export function drawMapExport(
	context: Context2D,
	layout: ExportLayout,
	image: CanvasImageSource | undefined,
	page: 'plan' | 'legend' = 'plan'
): void {
	context.fillStyle = COLORS.paper;
	context.fillRect(0, 0, layout.width, layout.height);

	if (page === 'legend') {
		if (!layout.legendPage) return;
		drawTitle(context, layout.legendPage.title);
		drawLegend(context, layout.legendPage);
		return;
	}

	drawTitle(context, layout.title);
	const { plan } = layout;
	if (image) context.drawImage(image, plan.x, plan.y, plan.width, plan.height);
	context.strokeStyle = COLORS.frame;
	context.lineWidth = Math.max(1, Math.round(2 * layout.scale));
	context.strokeRect(plan.x, plan.y, plan.width, plan.height);

	for (const polygon of layout.polygons) {
		context.beginPath();
		polygon.points.forEach((point, index) =>
			index === 0 ? context.moveTo(point.x, point.y) : context.lineTo(point.x, point.y)
		);
		context.closePath();
		context.fillStyle = COLORS.polygonFill;
		context.fill();
		context.lineJoin = 'round';
		context.strokeStyle = COLORS.ring;
		context.lineWidth = Math.max(3, Math.round(12 * layout.scale));
		context.stroke();
		context.strokeStyle = COLORS.polygonStroke;
		context.lineWidth = Math.max(2, Math.round(6 * layout.scale));
		context.stroke();
	}
	for (const badge of layout.badges) drawBadge(context, badge, layout.scale);
	if (layout.legend) drawLegend(context, layout.legend);
}

/** `plan-{slug}-{nom}.png` (FS PLAN-10) ; `suffix` distingue le fichier de légende. */
export function exportFilename(slug: string, name: string, suffix?: string): string {
	const part = (text: string) =>
		text
			.normalize('NFD')
			.replace(/[\u0300-\u036f]/g, '')
			.toLowerCase()
			.replace(/[^a-z0-9]+/g, '-')
			.replace(/^-+|-+$/g, '')
			.slice(0, 60);
	return ['plan', part(slug), part(name), suffix].filter(Boolean).join('-') + '.png';
}

export type RenderOptions = Omit<ExportLayoutOptions, 'scale' | 'measure'> & {
	/** Radical du nom de fichier : slug de l'évènement ou nom du lieu. */
	slug: string;
	/** Suffixe du fichier de légende séparé (`legende`). */
	legendSuffix?: string;
};

export type RenderedExport = {
	files: Array<{ blob: Blob; filename: string; width: number; height: number }>;
	/** Vrai si l'appareil n'a pas pu produire le canevas à 300 ppp : export à 150 ppp. */
	reduced: boolean;
	layout: ExportLayout;
};

async function loadFonts(): Promise<void> {
	if (typeof document === 'undefined' || !document.fonts) return;
	try {
		await Promise.all([
			document.fonts.load(`600 ${BADGE_FONT}px "IBM Plex Sans"`, '0123456789'),
			document.fonts.load(`400 ${LEGEND_FONT}px "IBM Plex Sans"`, 'Légende')
		]);
	} catch {
		// Police locale indisponible : la police de repli du navigateur est utilisée.
	}
}

function canvasToBlob(canvas: HTMLCanvasElement): Promise<Blob | null> {
	return new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
}

async function renderPage(
	layout: ExportLayout,
	image: CanvasImageSource | undefined,
	page: 'plan' | 'legend'
): Promise<Blob | undefined> {
	const canvas = document.createElement('canvas');
	canvas.width = layout.width;
	canvas.height = layout.height;
	const context = canvas.getContext('2d');
	if (!context || canvas.width !== layout.width || canvas.height !== layout.height)
		return undefined;
	try {
		drawMapExport(context, layout, image, page);
		// Un canevas trop grand pour l'appareil reste transparent : on le vérifie avant d'exporter.
		if (context.getImageData(0, 0, 1, 1).data[3] !== 255) return undefined;
		return (await canvasToBlob(canvas)) ?? undefined;
	} catch {
		return undefined;
	} finally {
		// Libère la mémoire du canevas sans attendre le ramasse-miettes.
		canvas.width = 0;
		canvas.height = 0;
	}
}

/**
 * Produit le PNG du plan (et celui de la légende en mode `separate`). `imageBlob` est l'image de
 * fond, lue par la couche réseau (`getFile`), donc disponible hors ligne si elle est en cache.
 */
export async function renderMapPng(
	map: ExportMap,
	imageBlob: Blob | undefined,
	options: RenderOptions
): Promise<RenderedExport> {
	await loadFonts();
	const image = imageBlob ? await createImageBitmap(imageBlob) : undefined;
	const probe = document.createElement('canvas').getContext('2d');
	try {
		for (const scale of [1, 0.5]) {
			const measure: Measure = probe
				? (text, fontPx, bold = false) => {
						probe.font = font(fontPx, bold ? 600 : 400);
						return probe.measureText(text).width;
					}
				: approximateMeasure;
			const layout = layoutMapExport(map, { ...options, scale, measure });
			const files: RenderedExport['files'] = [];
			const plan = await renderPage(layout, image, 'plan');
			if (!plan) continue;
			files.push({
				blob: plan,
				filename: exportFilename(options.slug, map.name),
				width: layout.width,
				height: layout.height
			});
			if (layout.legendPage) {
				const legend = await renderPage(layout, undefined, 'legend');
				if (!legend) continue;
				files.push({
					blob: legend,
					filename: exportFilename(options.slug, map.name, options.legendSuffix ?? 'legende'),
					width: layout.width,
					height: layout.height
				});
			}
			return { files, reduced: scale < 1, layout };
		}
		throw new Error('Canevas indisponible : export PNG impossible sur cet appareil.');
	} finally {
		image?.close();
	}
}

/** Produit puis enregistre (navigateur) ou partage (application) le ou les PNG. */
export async function exportMapPng(
	map: ExportMap,
	imageBlob: Blob | undefined,
	options: RenderOptions
): Promise<RenderedExport> {
	const rendered = await renderMapPng(map, imageBlob, options);
	for (const file of rendered.files) await saveFile(file.blob, file.filename);
	return rendered;
}
