/** Feuilles à imprimer du bénévolat (FS BENO-12) : par poste et par jour. Fonctions pures. */
import { dayOf, groupBy } from '#lib/schedule/days.ts';
import { whenText } from './format.ts';
import { isActive } from './staffing.ts';
import type { Assignment } from './types.ts';

export type SheetMode = 'post' | 'volunteer';
export type Sheet = { key: string; title: string; items: Assignment[] };
/** `day` et `postId` vides : tous les jours, tous les postes. */
export type SheetFilter = { mode: SheetMode; day: string; postId: string };

/** Affectations en vigueur, dans l'ordre du temps puis des noms. */
export const printable = (assignments: readonly Assignment[]): Assignment[] =>
	assignments
		.filter(isActive)
		.sort(
			(a, b) =>
				Date.parse(a.startsAt) - Date.parse(b.startsAt) ||
				a.volunteerName.localeCompare(b.volunteerName)
		);

/** Jours qui ont une feuille ; un créneau passant minuit compte au jour de son début. */
export const sheetDays = (items: readonly Assignment[], timeZone: string): string[] =>
	[...new Set(items.map(({ startsAt }) => dayOf(startsAt, timeZone)))].sort();

export const sheetPosts = (items: readonly Assignment[]): Array<{ id: string; name: string }> =>
	[...new Map(items.map(({ postId, postName }) => [postId, postName]))]
		.map(([id, name]) => ({ id, name }))
		.sort((a, b) => a.name.localeCompare(b.name));

export function sheetsOf(
	items: readonly Assignment[],
	{ mode, day, postId }: SheetFilter,
	timeZone: string,
	locale: string
): Sheet[] {
	const kept = items.filter(
		(item) =>
			(!day || dayOf(item.startsAt, timeZone) === day) && (!postId || item.postId === postId)
	);
	if (mode === 'post') {
		return groupBy(kept, ({ shiftId }) => shiftId).map(([key, group]) => ({
			key,
			title: group[0] ? `${group[0].postName} · ${whenText(group[0], timeZone, locale)}` : '',
			items: group
		}));
	}
	return groupBy(kept, ({ volunteerId }) => volunteerId)
		.map(([key, group]) => ({ key, title: group[0]?.volunteerName ?? '', items: group }))
		.sort((a, b) => a.title.localeCompare(b.title));
}
