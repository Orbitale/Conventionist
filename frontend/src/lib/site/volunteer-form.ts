/** Valeurs du formulaire bénévole ↔ corps de l'API. Fonctions pures. */
import type { ShiftWishInput } from '#lib/api/generated/model/shiftWishInput.ts';
import { resolveRange, type RangeDraft, type RangeProblem, type ResolvedRange } from './ranges.ts';

export type PostWish = {
	/** Créneaux existants cochés. */
	shiftIds: string[];
	/** Horaires proposés librement pour ce poste (BEN-03). */
	ranges: RangeDraft[];
};

export type WishDrafts = Record<string, PostWish>;

export const NO_WISH: PostWish = { shiftIds: [], ranges: [] };

/** Résout des plages ; rend la première anomalie trouvée. */
export function resolveRanges(
	drafts: readonly RangeDraft[],
	timeZone: string,
	now: Date
): { ranges: ResolvedRange[]; problem?: RangeProblem } {
	const ranges: ResolvedRange[] = [];
	for (const draft of drafts) {
		const resolved = resolveRange(draft, timeZone, now);
		if (typeof resolved === 'string') return { ranges, problem: resolved };
		ranges.push(resolved);
	}
	return { ranges };
}

/** Première anomalie des horaires proposés, tous postes confondus. */
export function wishProblem(
	wishes: WishDrafts,
	timeZone: string,
	now: Date
): RangeProblem | undefined {
	for (const wish of Object.values(wishes)) {
		const { problem } = resolveRanges(wish.ranges, timeZone, now);
		if (problem) return problem;
	}
	return undefined;
}

/** Horaire proposé pour un poste, avec sa précision éventuelle (BEN-01). */
export function rangeWish(
	postId: string,
	{ comment }: Pick<RangeDraft, 'comment'>,
	range: ResolvedRange
): ShiftWishInput {
	const text = comment?.trim();
	return { postId, ...range, ...(text ? { comment: text } : {}) };
}

export function toWishes(wishes: WishDrafts, timeZone: string, now: Date): ShiftWishInput[] {
	return Object.entries(wishes).flatMap(([postId, wish]) => [
		...wish.shiftIds.map((shiftId) => ({ postId, shiftId })),
		...wish.ranges.flatMap((draft) => {
			const range = resolveRange(draft, timeZone, now);
			return typeof range === 'string' ? [] : [rangeWish(postId, draft, range)];
		})
	]);
}
