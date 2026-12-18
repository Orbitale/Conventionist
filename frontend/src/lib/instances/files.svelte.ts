/**
 * Fichiers produits par l'API, dans l'application (FS MOB-05) : sur Android, le choix est laissé
 * entre la feuille de partage et l'enregistrement sur l'appareil (`FileHandoff.svelte`) ; sur
 * ordinateur, la boîte d'enregistrement s'ouvre directement.
 */
import { blobToBase64 } from '#lib/api/base64.ts';
import type { FileSaver } from '#lib/api/files.ts';
import { translate } from '#lib/i18n/index.ts';
import { notifyError, notifySuccess } from '#lib/ui/feedback.svelte.ts';
import { onAccountForgotten } from '#lib/session/personal-state.ts';
import { native } from './native.ts';
import { isAndroidApp } from './platform.ts';

type Handoff = { blob: Blob; filename: string; done: () => void };

const state = $state<{ current: Handoff | null; busy: boolean }>({ current: null, busy: false });

// Un document produit pour un compte n'est pas proposé à la personne suivante.
onAccountForgotten(() => {
	state.current?.done();
	state.current = null;
});

export const handoff = {
	get filename(): string | undefined {
		return state.current?.filename;
	},
	get busy(): boolean {
		return state.busy;
	}
};

async function save(blob: Blob, filename: string): Promise<void> {
	const { saved } = await native.saveFile(filename, blob.type, await blobToBase64(blob));
	if (saved) notifySuccess(translate('mobile.file.saved', { name: filename }));
}

export const nativeFileSaver: FileSaver = (blob, filename) => {
	if (!isAndroidApp()) return save(blob, filename);
	return new Promise((done) => {
		state.current = { blob, filename, done };
	});
};

export async function finishHandoff(action: 'share' | 'save' | 'cancel'): Promise<void> {
	const current = state.current;
	if (!current || state.busy) return;
	state.busy = true;
	try {
		const { blob, filename } = current;
		if (action === 'share') {
			await native.shareFile(filename, blob.type, await blobToBase64(blob));
		} else if (action === 'save') await save(blob, filename);
	} catch (error) {
		notifyError(error);
	} finally {
		state.busy = false;
		state.current = null;
		current.done();
	}
}
