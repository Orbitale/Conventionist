/**
 * Données d'un plan en LECTURE, communes à `getMapView` (`MapView`), `getPublicEventMap`
 * (`PublicMap`) et à l'éditeur : c'est la forme attendue par `MapView.svelte` et par l'export PNG.
 */
import type { Point, Shape } from './geometry.ts';
import type { LocationType } from './legend.ts';

export type MapViewElement = {
	id: string;
	locationId: string;
	fullName: string;
	type: LocationType;
	shape: Shape;
	points: readonly Point[];
	number: number;
	labelHidden?: boolean;
};

export type MapViewData = {
	id?: string;
	name: string;
	imageId: string;
	imageWidth: number;
	imageHeight: number;
	elements: readonly MapViewElement[];
};

/** Dernier segment d'un nom complet « étage › salle › stand » : le libellé court posé sur le plan. */
export function shortName(fullName: string): string {
	const parts = fullName.split('›');
	return (parts[parts.length - 1] ?? fullName).trim();
}

/** Chemin d'API de l'image d'un plan (`getFile`). */
export function mapImagePath(imageId: string): string {
	return `/api/files/${encodeURIComponent(imageId)}`;
}

/**
 * Lecture de l'image de fond par l'appelant. Le site public s'en sert pour garder l'image d'un plan
 * public dans le cache hors ligne du visiteur (FS HL-05).
 */
export type LoadPlanImage = (imageId: string) => Promise<Blob>;
