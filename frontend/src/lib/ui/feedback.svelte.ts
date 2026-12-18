/**
 * Retours à l'utilisateur (FS RT-05, A11Y-06) : notifications annoncées par une région live, et
 * confirmation qui nomme l'objet (FS RT-03).
 *
 *     notifySuccess($_('venues.saved', { values: { name } }));
 *     notifyError(error);                       // message traduit selon le type d'erreur
 *     if (await confirmDeletion(venue.name)) …  // « Supprimer « Salle des fêtes » ? »
 *
 * Les textes passés sont DÉJÀ traduits. L'affichage dépend de la zone : dans l'organisation,
 * `ManageLayout` branche la modale et les notifications de SvelteAdmin ; ailleurs, `FeedbackHost`.
 */
import { describeError } from '#lib/api/errors.ts';
import { translate, translateOr } from '#lib/i18n/index.ts';

export type NoticeKind = 'success' | 'error' | 'info' | 'warning';
export type Notice = { id: number; kind: NoticeKind; title: string; subtitle?: string };

export type ConfirmOptions = {
	title: string;
	message: string;
	/** Action destructrice : bouton rouge. */
	danger?: boolean;
	confirmLabel?: string;
	cancelLabel?: string;
};

export type FeedbackSink = {
	notify(notice: Omit<Notice, 'id'>): void;
	confirm(options: ConfirmOptions): Promise<boolean>;
};

/** Durée d'affichage d'une notification non bloquante ; une erreur reste jusqu'à sa fermeture. */
export const NOTICE_TIMEOUT_MS = 6_000;

type PendingConfirm = ConfirmOptions & { id: number; resolve: (answer: boolean) => void };

const state = $state<{ notices: Notice[]; confirms: PendingConfirm[] }>({
	notices: [],
	confirms: []
});
let nextId = 1;

/** File affichée par `FeedbackHost`. */
export const feedback = {
	get notices(): Notice[] {
		return state.notices;
	},
	/** Demande de confirmation en cours (la plus ancienne), ou `undefined`. */
	get confirmRequest(): (ConfirmOptions & { id: number }) | undefined {
		return state.confirms[0];
	}
};

export function dismissNotice(id: number): void {
	state.notices = state.notices.filter((notice) => notice.id !== id);
}

export function answerConfirm(id: number, answer: boolean): void {
	const request = state.confirms.find((candidate) => candidate.id === id);
	if (!request) return;
	state.confirms = state.confirms.filter((candidate) => candidate.id !== id);
	request.resolve(answer);
}

const queueSink: FeedbackSink = {
	notify(notice) {
		const id = nextId++;
		state.notices = [...state.notices, { ...notice, id }];
		if (notice.kind !== 'error') setTimeout(() => dismissNotice(id), NOTICE_TIMEOUT_MS);
	},
	confirm(options) {
		return new Promise((resolve) => {
			state.confirms = [...state.confirms, { ...options, id: nextId++, resolve }];
		});
	}
};

let sink: FeedbackSink = queueSink;

/** Branche un autre affichage (SvelteAdmin dans `ManageLayout`). `undefined` rétablit `FeedbackHost`. */
export function setFeedbackSink(next: FeedbackSink | undefined): void {
	sink = next ?? queueSink;
}

export function notify(kind: NoticeKind, title: string, subtitle?: string): void {
	sink.notify({ kind, title, ...(subtitle ? { subtitle } : {}) });
}

export const notifySuccess = (title: string, subtitle?: string) =>
	notify('success', title, subtitle);
export const notifyInfo = (title: string, subtitle?: string) => notify('info', title, subtitle);
export const notifyWarning = (title: string, subtitle?: string) =>
	notify('warning', title, subtitle);

/** Texte traduit d'une erreur quelconque (voir `describeError`). */
export function errorText(error: unknown): string {
	const { key, values } = describeError(error);
	// Conflit métier dont le chantier n'a pas (encore) fourni la traduction : message générique.
	return translateOr(key, translate('errors.conflict.generic'), values);
}

/** Notifie une erreur avec un message qui dit quoi faire. */
export function notifyError(error: unknown): void {
	notify('error', errorText(error));
}

export function confirm(options: ConfirmOptions): Promise<boolean> {
	return sink.confirm(options);
}

/** Confirmation de suppression qui nomme l'objet (FS RT-03). */
export function confirmDeletion(objectName: string, consequence?: string): Promise<boolean> {
	return confirm({
		title: translate('ui.confirm.deleteTitle', { name: objectName }),
		message: consequence ?? translate('ui.confirm.deleteMessage', { name: objectName }),
		danger: true,
		confirmLabel: translate('ui.confirm.delete')
	});
}

/** Tests uniquement. */
export function resetFeedbackForTests(): void {
	state.notices = [];
	state.confirms = [];
	sink = queueSink;
}
