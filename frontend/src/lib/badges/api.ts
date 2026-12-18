import { api } from '#lib/api/errors.ts';
import {
	generateBadgesPdf,
	generateBlankBadgesPdf,
	listBadgeTypes
} from '#lib/api/generated/endpoints/badge/badge.ts';
import { collection } from '#lib/ui/list/hydra.ts';
import type { BadgeType } from './types.ts';

export const fetchBadgeTypes = async (eventId: string): Promise<BadgeType[]> =>
	collection<BadgeType>(await api(listBadgeTypes(eventId))).member;

/** L'API s'accorde 60 s par génération : on attend un peu plus qu'elle. */
const PDF = { headers: { Accept: 'application/pdf' }, timeoutMs: 75_000 };

const asPdf = (data: unknown): Blob => {
	if (!(data instanceof Blob)) throw new Error('Réponse PDF inattendue');
	return data;
};

/** Badges d'une sélection, ou de toute la liste (`undefined`) sans les entrées « à retirer ». */
export const badgesPdf = async (typeId: string, entryIds?: string[]): Promise<Blob> =>
	asPdf(await api(generateBadgesPdf(typeId, entryIds ? { entryIds } : {}, PDF)));

export const blankPdf = async (typeId: string, count: number): Promise<Blob> =>
	asPdf(await api(generateBlankBadgesPdf(typeId, { count }, PDF)));
