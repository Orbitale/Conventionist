/**
 * Proposition commencée sans compte (FS PROP-04) : la saisie est gardée sur CET appareil le temps
 * de créer un compte ou de se connecter, puis restaurée. Effacée à l'envoi, ou après 7 jours.
 */
import { localizePath } from '#lib/i18n/index.ts';
import type { ProposalValues } from './proposal.ts';

const KEY = 'conventionist:proposal-draft';
const LIFETIME_MS = 7 * 24 * 60 * 60 * 1000;

type Draft = { slug: string; savedAt: number; values: ProposalValues };

export function parseDraft(raw: string | null, now: number): Draft | undefined {
	if (!raw) return undefined;
	try {
		const draft = JSON.parse(raw) as Partial<Draft>;
		const valid =
			typeof draft.slug === 'string' &&
			typeof draft.savedAt === 'number' &&
			now - draft.savedAt < LIFETIME_MS &&
			typeof draft.values === 'object' &&
			draft.values !== null;
		return valid ? (draft as Draft) : undefined;
	} catch {
		return undefined;
	}
}

function stored(): Draft | undefined {
	try {
		return parseDraft(localStorage.getItem(KEY), Date.now());
	} catch {
		return undefined;
	}
}

export function saveProposalDraft(slug: string, values: ProposalValues): void {
	try {
		localStorage.setItem(KEY, JSON.stringify({ slug, savedAt: Date.now(), values }));
	} catch {
		// Stockage indisponible : la saisie devra être refaite.
	}
}

export function readProposalDraft(slug: string): ProposalValues | undefined {
	const draft = stored();
	return draft?.slug === slug ? draft.values : undefined;
}

export function clearProposalDraft(): void {
	try {
		localStorage.removeItem(KEY);
	} catch {
		// Rien à effacer.
	}
}

export const proposePath = (slug: string): string =>
	`/account/propose?event=${encodeURIComponent(slug)}`;

/** Chemin complet de la proposition en attente, ou `undefined`. */
export function proposalDraftPath(locale: string): string | undefined {
	const draft = stored();
	return draft ? localizePath(locale, proposePath(draft.slug)) : undefined;
}
